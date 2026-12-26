<script setup>
import { ref, computed, onMounted, watch } from 'vue'
import {
  ArrowLeft,
  Calendar,
  Building2,
  Users,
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
  AlertCircle,
  Sparkles,
  ChevronRight,
  ChevronDown,
  ShieldCheck,
  UserCheck,
  FileCheck2,
  FileText,
  Upload,
  Image,
  Star,
  Check,
  Search,
  HelpCircle,
  Layers,
  FileSpreadsheet,
  Download,
  Presentation,
  X
} from 'lucide-vue-next'
import apiClient from '@/api/client'
import { useAuthStore } from '@/stores/auth'
import SubpageHeader from '@/components/SubpageHeader.vue'
import ClassAttendanceTab from '@/components/modules/classes/ClassAttendanceTab.vue'
import { downloadClassAttachment, fetchClassAttachmentBlobUrl } from '@/utils/classAttachment'
import { useI18n } from '@/i18n'
import { useConfirm } from '@/composables/useConfirm'

const { l, t } = useI18n()
const { confirmAction } = useConfirm()

const props = defineProps({
  initialProgramId: {
    type: [Number, String],
    default: null
  },
  editClassId: {
    type: [Number, String],
    default: null
  }
})

const emit = defineEmits(['back', 'created'])
const auth = useAuthStore()

const isEditMode = computed(() => !!props.editClassId)
const loadingInit = ref(true)
const isSubmitting = ref(false)
const feedback = ref({ type: '', message: '' })
const loadedClassStatus = ref('APPROVED')

// Tabbed Navigation UI (Matches ClassDetailPage View Details layout)
// 'overview' | 'materials' | 'evaluation' | 'documentation' | 'roster'
const activeTab = ref('overview')

// Master data lists
const tnaProposals = ref([])
const allPrograms = ref([])
const masterFacilitators = ref([])
const masterPegawai = ref([])
const masterLocations = ref([])
const otherBatchEnrollments = ref([])
const loadedClassDetail = ref(null)
const loadedClassStats = ref({})

// Master Pegawai Modal & Selection State
const showPegawaiModal = ref(false)
const searchPegawai = ref('')
const filterPegawaiDept = ref('')
const selectedPegawaiIds = ref([])
const selectedQuickKaryawanId = ref('')

// Form State matching SS2 Excel Wireframe
const form = ref({
  tna_id: null,
  program_id: props.initialProgramId || '',
  class_code: '',
  pic_name: auth.user?.name || 'Budi Pratama (Super Admin)',
  batch_name: '',
  method: 'In-Classroom',
  start_date: new Date().toISOString().substring(0, 10),
  end_date: new Date(Date.now() + 2 * 86400000).toISOString().substring(0, 10),
  daily_schedule: '08:30 - 16:30 WIB',
  duration_hours: 8,
  duration_days: 1,
  location_or_url: 'Ruang 1 - BWS Corporate Learning Center',
  max_quota: 25,
  is_unlimited: false,
  trainer_name: 'PT Mitra Konsultan Perbankan',
  passing_grade: 70,
  description: '',
  notes: '',
  auto_approve: true,
  
  // SS2 Section: Agenda
  sessions: [],
  
  // SS2 Section: Document
  documents: [],
  
  // SS2 Section: Upload Documentation (Foto 1 - 10)
  documentation_photos: Array.from({ length: 10 }, (_, i) => ({
    photo_number: i + 1,
    name: `Foto ${i + 1}`,
    file_name: '',
    file_path: '',
    preview_url: ''
  })),

  // SS2 Section: Evaluation (9 Pertanyaan Skala 1 - 4)
  evaluation_config: [
    { id: 1, category: 'Materi', question: 'Memberikan manfaat dalam meningkatkan wawasan pengetahuan', rating: 4 },
    { id: 2, category: 'Materi', question: 'Memberikan manfaat dalam menunjang kinerja pekerjaan', rating: 4 },
    { id: 3, category: 'Materi', question: 'Tampilan presentasi modul dapat dimengerti', rating: 4 },
    { id: 4, category: 'Pengajar', question: 'Kemampuan menjelaskan materi dengan bahasa yang mudah dipahami', rating: 4 },
    { id: 5, category: 'Pengajar', question: 'Menguasai isi materi yang dibawakan', rating: 4 },
    { id: 6, category: 'Pengajar', question: 'Kemampuan menciptakan suasana belajar yang efektif baik dari sisi metode dan waktu', rating: 4 },
    { id: 7, category: 'Kepanitiaan', question: 'Dukungan panitia terhadap kelancaran proses pelatihan', rating: 4 },
    { id: 8, category: 'Kepanitiaan', question: 'Dukungan panitia terhadap pemenuhan kebutuhan peserta pelatihan', rating: 4 },
    { id: 9, category: 'Kepanitiaan', question: 'Etika panitia dalam berinteraksi dengan peserta pelatihan', rating: 4 }
  ],

  enrolled_participants: []
})

const evalMasterCategories = ref([])
const evalMasterQuestions = ref([])
const masterMaterials = ref([])

// Quick-create material modal state
const showNewMaterialModal = ref(false)
const newMaterialTargetRowIdx = ref(null)
const isCreatingMaterial = ref(false)
const newMaterialFacSearch = ref('')
const newMaterialForm = ref({
  code: '',
  name: '',
  facilitator_ids: []
})

const materialSelectOptions = computed(() =>
  masterMaterials.value
    .filter(m => m.is_active !== false)
    .map(m => ({
      value: m.id,
      label: `${m.code} — ${m.name}`,
      subLabel: m.default_facilitator
        ? `${l('Default Facilitator:', 'Fasilitator Default:')} ${m.default_facilitator}`
        : (m.facilitators?.length ? m.facilitators.map(f => f.name).join(', ') : '')
    }))
)

const filteredFacilitatorsForNewMaterial = computed(() => {
  const active = masterFacilitators.value.filter(f => f.is_active !== false)
  if (!newMaterialFacSearch.value.trim()) return active
  const q = newMaterialFacSearch.value.toLowerCase()
  return active.filter(f => f.name?.toLowerCase().includes(q) || f.code?.toLowerCase().includes(q))
})

function onMaterialSelected(item, val) {
  if (val === '' || val === null || val === undefined) {
    item.training_material_id = ''
    item.topic = ''
    return
  }
  const mat = masterMaterials.value.find(m => String(m.id) === String(val))
  if (mat) {
    item.training_material_id = mat.id
    item.material_code = mat.code || item.material_code
    item.topic = mat.name
    if (!item.trainer_name) {
      item.trainer_name = mat.default_facilitator || mat.facilitators?.[0]?.name || form.value.trainer_name || ''
    }
  } else {
    item.training_material_id = ''
    item.topic = String(val).trim()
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

function clearMaterialFile(item) {
  item.material_file_name = ''
  item.material_file_path = ''
}

function openQuickMaterialModal(rowIdx = null) {
  newMaterialTargetRowIdx.value = rowIdx
  newMaterialFacSearch.value = ''
  newMaterialForm.value = {
    code: '',
    name: '',
    facilitator_ids: []
  }
  showNewMaterialModal.value = true
}

function toggleNewMaterialFacilitator(id) {
  const idx = newMaterialForm.value.facilitator_ids.indexOf(id)
  if (idx === -1) {
    newMaterialForm.value.facilitator_ids.push(id)
  } else {
    newMaterialForm.value.facilitator_ids.splice(idx, 1)
  }
}

async function saveQuickMaterial() {
  if (!newMaterialForm.value.name.trim()) return
  isCreatingMaterial.value = true
  try {
    const { data } = await apiClient.post('/training-materials', {
      code: newMaterialForm.value.code.trim() || null,
      name: newMaterialForm.value.name.trim(),
      facilitator_ids: newMaterialForm.value.facilitator_ids,
      is_active: true
    })
    const created = data.material
    if (created) {
      masterMaterials.value.push(created)
      const defaultTrainer = created.default_facilitator || created.facilitators?.[0]?.name || form.value.trainer_name || ''
      if (newMaterialTargetRowIdx.value !== null && form.value.sessions[newMaterialTargetRowIdx.value]) {
        const row = form.value.sessions[newMaterialTargetRowIdx.value]
        row.training_material_id = created.id
        row.topic = created.name
        row.trainer_name = defaultTrainer
      } else {
        form.value.sessions.push({
          session_number: form.value.sessions.length + 1,
          training_material_id: created.id,
          topic: created.name,
          session_date: form.value.start_date || new Date().toISOString().substring(0, 10),
          duration_hours: 2,
          trainer_name: defaultTrainer,
          material_file_name: '',
          material_file_path: ''
        })
      }
    }
    showNewMaterialModal.value = false
  } catch (err) {
    feedback.value = {
      type: 'error',
      message: err.response?.data?.message || l('Failed to add new material.', 'Gagal menambahkan materi baru.')
    }
  } finally {
    isCreatingMaterial.value = false
  }
}

const evalCategoryOptions = computed(() => {
  if (evalMasterCategories.value.length > 0) {
    return evalMasterCategories.value
      .filter(c => c.is_active)
      .map(c => ({
        value: c.name_id,
        label: l(c.name_en, c.name_id)
      }))
  }
  return [
    { value: 'Materi', label: l('Material', 'Materi') },
    { value: 'Pengajar', label: l('Trainer', 'Pengajar') },
    { value: 'Kepanitiaan', label: l('Committee', 'Kepanitiaan') }
  ]
})

function getEvalQuestionSelectOptions(categoryName) {
  const active = evalMasterQuestions.value.filter(q => {
    if (!q.is_active || q.category?.is_active === false) return false
    if (!categoryName) return true
    return q.category?.name_id === categoryName || q.category?.name_en === categoryName
  })
  return active.map(q => ({
    value: q.id,
    label: `[${q.code}] ${l(q.question_en, q.question_id)}`
  }))
}

function onEvalQuestionSelected(item, questionId) {
  const found = evalMasterQuestions.value.find(q => Number(q.id) === Number(questionId))
  if (!found) return
  item.master_question_id = found.id
  item.code = found.code
  item.category = found.category?.name_id || item.category
  item.question_en = found.question_en
  item.question_id = found.question_id
  item.question = l(found.question_en, found.question_id)
}

const defaultEvalQuestionsEn = {
  1: 'Beneficial for expanding knowledge and insights',
  2: 'Helpful in supporting daily job performance',
  3: 'Module presentation slides are clear and easy to understand',
  4: 'Ability to explain material in clear and understandable language',
  5: 'Demonstrates mastery of the subject matter delivered',
  6: 'Ability to create an effective learning environment in terms of method and time management',
  7: 'Committee support for smooth training delivery',
  8: 'Committee responsiveness in fulfilling participant training needs',
  9: 'Committee professionalism and etiquette when interacting with participants'
}

const defaultEvalQuestionsId = {
  1: 'Memberikan manfaat dalam meningkatkan wawasan pengetahuan',
  2: 'Memberikan manfaat dalam menunjang kinerja pekerjaan',
  3: 'Tampilan presentasi modul dapat dimengerti',
  4: 'Kemampuan menjelaskan materi dengan bahasa yang mudah dipahami',
  5: 'Menguasai isi materi yang dibawakan',
  6: 'Kemampuan menciptakan suasana belajar yang efektif baik dari sisi metode dan waktu',
  7: 'Dukungan panitia terhadap kelancaran proses pelatihan',
  8: 'Dukungan panitia terhadap pemenuhan kebutuhan peserta pelatihan',
  9: 'Etika panitia dalam berinteraksi dengan peserta pelatihan'
}

function getEvalCategoryLabel(cat) {
  if (cat === 'Materi') return l('Material', 'Materi')
  if (cat === 'Pengajar') return l('Trainer', 'Pengajar')
  if (cat === 'Kepanitiaan') return l('Committee', 'Kepanitiaan')
  return cat
}

function getEvalQuestionDisplay(item) {
  if (item.question_en || item.question_id) {
    return l(item.question_en || item.question, item.question_id || item.question)
  }
  if (!item.is_custom && defaultEvalQuestionsEn[item.id]) {
    return l(defaultEvalQuestionsEn[item.id], defaultEvalQuestionsId[item.id])
  }
  return item.question
}

function addEvaluationItem() {
  const nextId = form.value.evaluation_config.reduce((max, item) => Math.max(max, Number(item.id) || 0), 0) + 1
  form.value.evaluation_config.push({
    id: nextId,
    master_question_id: '',
    category: evalCategoryOptions.value[0]?.value || 'Materi',
    question: '',
    is_custom: true
  })
}

function removeEvaluationItem(idx) {
  form.value.evaluation_config.splice(idx, 1)
}

// Active TNA proposals
const activeTnaList = computed(() => {
  return tnaProposals.value.filter(t => t.tna_status === 'Aktif')
})

const displayedTnaList = computed(() => {
  const list = [...activeTnaList.value]
  if (form.value.tna_id) {
    const cur = tnaProposals.value.find(t => Number(t.id) === Number(form.value.tna_id))
    if (cur && !list.some(t => Number(t.id) === Number(cur.id))) {
      list.unshift(cur)
    }
  }
  return list.length > 0 ? list : tnaProposals.value
})

// Selected TNA
const selectedTna = computed(() => {
  if (!form.value.tna_id) return null
  return tnaProposals.value.find(t => Number(t.id) === Number(form.value.tna_id)) || null
})

// Programs filtered by chosen TNA (or all programs if TNA has no filter)
const filteredPrograms = computed(() => {
  if (!form.value.tna_id) return allPrograms.value
  return allPrograms.value.filter(
    p => Number(p.tna_proposal_id) === Number(form.value.tna_id) || Number(p.id) === Number(form.value.program_id)
  )
})

// Selected Program
const selectedProgram = computed(() => {
  if (!form.value.program_id) return null
  return allPrograms.value.find(p => Number(p.id) === Number(form.value.program_id)) || null
})

const isOpenForAllClass = computed(() =>
  Boolean(selectedProgram.value?.execution_type === 'OPEN_FOR_ALL' || form.value.is_unlimited)
)

const programPeriodStart = computed(() =>
  selectedProgram.value?.start_date ? String(selectedProgram.value.start_date).substring(0, 10) : ''
)
const programPeriodEnd = computed(() =>
  selectedProgram.value?.end_date ? String(selectedProgram.value.end_date).substring(0, 10) : ''
)

const datePeriodViolation = computed(() => {
  const s = form.value.start_date ? String(form.value.start_date).substring(0, 10) : ''
  const e = form.value.end_date ? String(form.value.end_date).substring(0, 10) : ''
  if (s && e && e < s) {
    return {
      en: 'Hard Warning: Class End Date cannot be earlier than Start Date.',
      id: 'Peringatan Keras: Tanggal selesai kelas tidak boleh lebih awal dari tanggal mulai.'
    }
  }
  const ps = programPeriodStart.value
  const pe = programPeriodEnd.value
  if ((ps && s && s < ps) || (pe && e && e > pe) || (ps && e && e < ps) || (pe && s && s > pe)) {
    const label = `${ps || '...'} s.d. ${pe || '...'}`
    return {
      en: `Hard Warning: Class schedule dates must fall within the Program Date Period (${label}).`,
      id: `Peringatan Keras: Tanggal pelaksanaan kelas wajib masuk dalam Date Period Program (${label}).`
    }
  }
  return null
})
// Available Nominations from Selected Program
const availableNominations = computed(() => {
  return selectedProgram.value?.participants || []
})

const uploadedPhotosCount = computed(() =>
  form.value.documentation_photos.filter(p => Boolean(p.file_name || p.file_path || p.preview_url)).length
)

function calcInclusiveDays(start, end) {
  if (!start || !end) return 1
  const s = new Date(`${String(start).substring(0, 10)}T00:00:00`)
  const e = new Date(`${String(end).substring(0, 10)}T00:00:00`)
  if (Number.isNaN(s.getTime()) || Number.isNaN(e.getTime()) || e < s) return 1
  return Math.max(1, Math.round((e - s) / 86400000) + 1)
}

function onDatesChanged() {
  form.value.duration_days = calcInclusiveDays(form.value.start_date, form.value.end_date)
}

function formatRupiah(num) {
  if (num === null || num === undefined) return 'Rp 0'
  return new Intl.NumberFormat('id-ID', {
    style: 'currency',
    currency: 'IDR',
    maximumFractionDigits: 0
  }).format(num)
}

function onTnaChange() {
  // If current program doesn't belong to this TNA, clear or pick first
  if (form.value.program_id) {
    const p = allPrograms.value.find(prog => Number(prog.id) === Number(form.value.program_id))
    if (p && Number(p.tna_proposal_id) !== Number(form.value.tna_id)) {
      const firstProg = filteredPrograms.value[0]
      form.value.program_id = firstProg ? firstProg.id : ''
      onProgramSelected()
    }
  } else {
    const firstProg = filteredPrograms.value[0]
    if (firstProg) {
      form.value.program_id = firstProg.id
      onProgramSelected()
    }
  }
}

function onProgramSelected() {
  if (!selectedProgram.value) return
  const prog = selectedProgram.value

  // Sync TNA if not set
  if (prog.tna_proposal_id && !form.value.tna_id) {
    form.value.tna_id = prog.tna_proposal_id
  }

  // Pre-fill location & trainer from program
  if (prog.location && (!form.value.location_or_url || form.value.location_or_url.startsWith('Ruang 1'))) {
    form.value.location_or_url = prog.location
  }
  if (prog.facilitator) {
    form.value.trainer_name = prog.facilitator
  }
  if (prog.passing_grade) {
    form.value.passing_grade = prog.passing_grade
  }

  // Suggest batch name based on existing count (Supports: 1 program multiple classes!)
  if (!isEditMode.value) {
    form.value.batch_name = prog.title || ''
    
    // Auto populate initial participants from program nominations
    if (prog.participants && prog.participants.length > 0 && form.value.enrolled_participants.length === 0) {
      form.value.enrolled_participants = prog.participants.map(p => ({
        nik: p.nik || '',
        name: p.name,
        department: p.department || prog.department,
        branch: p.branch || 'Kantor Pusat',
        position: p.position || 'Staff'
      }))
    }
  }

  // Auto-populate materials from selected Program (Materi & Hari are read-only from Program; Fasilitator is editable)
  if (!isEditMode.value) {
    populateMaterialsFromProgram(prog)
  }
}

function populateMaterialsFromProgram(prog) {
  const progMats = Array.isArray(prog?.materials) ? prog.materials : []
  if (progMats.length > 0) {
    form.value.sessions = progMats.map((pm, idx) => {
      const matchedMat = pm.training_material_id
        ? masterMaterials.value.find(m => Number(m.id) === Number(pm.training_material_id))
        : masterMaterials.value.find(m => m.code === pm.material_code || m.name?.toLowerCase() === (pm.material_name || '').toLowerCase())
      const modulePath = pm.location_or_url || ''
      const hasModule = Boolean(modulePath && (String(modulePath).includes('attachments') || String(modulePath).startsWith('http')))
      return {
        session_number: idx + 1,
        training_material_id: pm.training_material_id || matchedMat?.id || '',
        material_code: pm.material_code || matchedMat?.code || `MAT-${String(idx + 1).padStart(3, '0')}`,
        topic: pm.material_name || matchedMat?.name || `Materi ${idx + 1}`,
        day: Math.max(1, parseInt(pm.day ?? 1, 10) || 1),
        session_date: form.value.start_date || new Date().toISOString().substring(0, 10),
        duration_hours: 2,
        trainer_name: pm.trainer_name || matchedMat?.default_facilitator || matchedMat?.facilitators?.[0]?.name || prog.facilitator || form.value.trainer_name || '',
        material_file_name: pm.material_file_name || (hasModule ? String(modulePath).split('/').pop() : ''),
        material_file_path: hasModule ? modulePath : ''
      }
    })
  } else {
    form.value.sessions = []
  }
}

function mapApiSessionsToForm(c) {
  if (c?.sessions && c.sessions.length > 0) {
    const progMats = Array.isArray(c.program?.materials) ? c.program.materials : []
    return c.sessions.map((s, idx) => {
      const matchedMat = s.training_material_id
        ? masterMaterials.value.find(m => Number(m.id) === Number(s.training_material_id))
        : masterMaterials.value.find(m => m.name?.toLowerCase() === (s.topic || s.session_name || '').toLowerCase())
      const matchedProgMat = progMats.find((pm, pIdx) =>
        (pm.training_material_id && s.training_material_id && Number(pm.training_material_id) === Number(s.training_material_id)) ||
        (pm.material_code && s.material_code && pm.material_code.toLowerCase() === s.material_code.toLowerCase()) ||
        (pm.material_name && s.topic && pm.material_name.toLowerCase() === s.topic.toLowerCase()) ||
        pIdx === idx
      )
      const modLoc = (s.location_or_url && (String(s.location_or_url).includes('attachments') || String(s.location_or_url).startsWith('http')))
        ? s.location_or_url
        : (matchedProgMat?.location_or_url || '')
      return {
        id: s.id,
        session_number: s.session_number || idx + 1,
        training_material_id: matchedMat?.id || s.training_material_id || '',
        material_code: s.material_code || matchedProgMat?.material_code || matchedMat?.code || `MAT-${String(idx + 1).padStart(3, '0')}`,
        topic: s.topic || s.session_name || matchedMat?.name || `Materi ${idx + 1}`,
        day: Math.max(1, parseInt(s.day ?? matchedProgMat?.day ?? 1, 10) || 1),
        session_date: s.session_date ? s.session_date.substring(0, 10) : (c.start_date ? c.start_date.substring(0, 10) : ''),
        duration_hours: Number(s.duration_hours || 2),
        trainer_name: s.trainer_name || matchedProgMat?.trainer_name || c.trainer_name || '',
        material_file_name: s.material_file_name || matchedProgMat?.material_file_name || (modLoc ? String(modLoc).split('/').pop() : ''),
        material_file_path: modLoc
      }
    })
  }
  return []
}

// Add Document (ss2: Add Document [+])
function addDocumentRow() {
  const nextNum = form.value.documents.length + 1
  form.value.documents.push({
    id: Date.now() + Math.random(),
    label: `${l('File', 'Berkas')} ${nextNum}`,
    name: nextNum === 1
      ? l('Official Training Invitation Letter', 'Surat Undangan Pelatihan Resmi')
      : nextNum === 2
      ? l('Terms of Reference (TOR)', 'Kerangka Acuan Kerja (TOR)')
      : l(`Supporting Document ${nextNum}`, `Dokumen Pendukung ${nextNum}`),
    file_name: '',
    file_path: '',
    file_size: null
  })
}

function removeDocumentRow(idx) {
  form.value.documents.splice(idx, 1)
}

function generateDefaultMaterials() {
  const activeMats = masterMaterials.value.filter(m => m.is_active !== false).slice(0, 4)
  if (activeMats.length > 0) {
    form.value.sessions = activeMats.map((m, i) => ({
      session_number: i + 1,
      training_material_id: m.id,
      topic: m.name,
      session_date: form.value.start_date || new Date().toISOString().substring(0, 10),
      duration_hours: 2,
      trainer_name: m.default_facilitator || m.facilitators?.[0]?.name || form.value.trainer_name || l('BWS Facilitator Team', 'Tim Fasilitator BWS'),
      material_file_name: '',
      material_file_path: ''
    }))
    return
  }

  form.value.sessions = []
}

function addMaterialRow() {
  const nextNum = form.value.sessions.length + 1
  const firstMat = masterMaterials.value.find(m => m.is_active !== false)
  form.value.sessions.push({
    session_number: nextNum,
    training_material_id: firstMat?.id || '',
    material_code: firstMat?.code || `MAT-${String(nextNum).padStart(3, '0')}`,
    topic: firstMat?.name || '',
    day: 1,
    session_date: form.value.start_date || new Date().toISOString().substring(0, 10),
    duration_hours: 2,
    trainer_name: firstMat?.default_facilitator || firstMat?.facilitators?.[0]?.name || form.value.trainer_name || '',
    material_file_name: '',
    material_file_path: ''
  })
}

function removeMaterialRow(idx) {
  form.value.sessions.splice(idx, 1)
  form.value.sessions.forEach((s, i) => {
    s.session_number = i + 1
  })
}

async function handleAttachmentDownload(filePath, fileName) {
  if (!filePath) return
  try {
    await downloadClassAttachment(filePath, fileName)
  } catch (err) {
    feedback.value = {
      type: 'error',
      message: err.response?.data?.message || l('Failed to download attachment file.', 'Gagal mengunduh file lampiran.')
    }
  }
}

// Upload file for Training Material
async function handleMaterialFileUpload(e, session) {
  const file = e.target.files?.[0]
  if (!file) return
  try {
    const formData = new FormData()
    formData.append('file', file)
    formData.append('type', 'material')
    const { data } = await apiClient.post('/classes/upload-attachment', formData, {
      headers: { 'Content-Type': 'multipart/form-data' }
    })
    session.material_file_name = data.file_name
    session.material_file_path = data.file_path
  } catch (err) {
    feedback.value = {
      type: 'error',
      message: err.response?.data?.message || l('Failed to upload module file.', 'Gagal mengunggah berkas modul.')
    }
  } finally {
    if (e.target) e.target.value = ''
  }
}

// Upload file for Document
async function handleDocumentFileUpload(e, doc) {
  const file = e.target.files?.[0]
  if (!file) return
  try {
    const formData = new FormData()
    formData.append('file', file)
    formData.append('type', 'document')
    const { data } = await apiClient.post('/classes/upload-attachment', formData, {
      headers: { 'Content-Type': 'multipart/form-data' }
    })
    doc.file_name = data.file_name
    doc.file_path = data.file_path
    doc.file_size = data.file_size
  } catch (err) {
    feedback.value = {
      type: 'error',
      message: err.response?.data?.message || l('Failed to upload document file.', 'Gagal mengunggah berkas dokumen.')
    }
  } finally {
    if (e.target) e.target.value = ''
  }
}

// Upload Documentation Photo (Foto 1 s/d Foto 10)
async function handlePhotoUpload(e, photoItem) {
  const file = e.target.files[0]
  if (!file) return
  photoItem.preview_url = URL.createObjectURL(file)
  photoItem.file_name = file.name
  try {
    const formData = new FormData()
    formData.append('file', file)
    formData.append('type', 'photo')
    const { data } = await apiClient.post('/classes/upload-attachment', formData, {
      headers: { 'Content-Type': 'multipart/form-data' }
    })
    photoItem.file_path = data.file_path
  } catch (err) {
    // Fallback keep local preview
  }
}

function clearPhoto(photoItem) {
  photoItem.file_name = ''
  photoItem.file_path = ''
  photoItem.preview_url = ''
}

// Participant management
const newParticipant = ref({ nik: '', name: '', department: '', position: '' })

function addManualParticipant() {
  if (!newParticipant.value.name.trim()) return
  form.value.enrolled_participants.push({ ...newParticipant.value, branch: 'Kantor Pusat' })
  newParticipant.value = { nik: '', name: '', department: '', position: '' }
}

function removeParticipant(idx) {
  form.value.enrolled_participants.splice(idx, 1)
}

function selectAllNominations() {
  availableNominations.value.forEach(p => {
    if (!form.value.enrolled_participants.some(ep => ep.nik === p.nik || ep.name === p.name)) {
      form.value.enrolled_participants.push({
        nik: p.nik,
        name: p.name,
        department: p.department || selectedProgram.value?.department,
        branch: p.branch || 'Kantor Pusat',
        position: p.position || 'Staff'
      })
    }
  })
}

function clearAllParticipants() {
  form.value.enrolled_participants = []
}

// Import Participant CSV / Excel Modal State & Methods
const showParticipantImportModal = ref(false)
const participantImportFileName = ref('')
const participantImportError = ref('')
const participantImportParsed = ref([])
const participantImportMode = ref('append') // 'append' | 'replace'
const participantImportInputRef = ref(null)

function openParticipantImportModal() {
  participantImportFileName.value = ''
  participantImportError.value = ''
  participantImportParsed.value = []
  participantImportMode.value = 'append'
  showParticipantImportModal.value = true
}

function buildParticipantTemplateRows() {
  const header = ['NIK', 'Nama', 'Divisi / Unit Kerja', 'Jabatan', 'Kantor Cabang']
  const existing = (form.value.enrolled_participants || []).map(p => [
    p.nik || '',
    p.name || '',
    p.department || 'Operations',
    p.position || 'Staff',
    p.branch || 'Kantor Pusat'
  ])
  if (existing.length > 0) {
    return [header, ...existing]
  }
  const sampleFromMaster = (masterPegawai.value || []).slice(0, 3).map(k => [
    k.nik || '',
    k.nama || '',
    k.departemen || 'Operations',
    k.jabatan || 'Staff',
    k.kantor_cabang || 'Kantor Pusat'
  ])
  if (sampleFromMaster.length > 0) {
    return [header, ...sampleFromMaster]
  }
  return [
    header,
    ['BWS-2024-0045', 'Rina Kartika', 'Cabang Bandung', 'Teller', 'KC Bandung'],
    ['BWS-2024-0082', 'Bagus Pratama', 'Divisi Kredit', 'Credit Analyst', 'Kantor Pusat Sudirman']
  ]
}

async function downloadParticipantXlsxTemplate() {
  const XLSX = await import('xlsx')
  const rows = buildParticipantTemplateRows()
  const ws = XLSX.utils.aoa_to_sheet(rows)
  ws['!cols'] = [{ wch: 18 }, { wch: 28 }, { wch: 26 }, { wch: 22 }, { wch: 24 }]
  const wb = XLSX.utils.book_new()
  XLSX.utils.book_append_sheet(wb, ws, l('Participants', 'Peserta'))
  XLSX.writeFile(wb, l('BWS_Class_Participants_Template.xlsx', 'Templat_Peserta_Kelas_BWS.xlsx'))
}

async function downloadParticipantCsvTemplate() {
  const XLSX = await import('xlsx')
  const rows = buildParticipantTemplateRows()
  const ws = XLSX.utils.aoa_to_sheet(rows)
  const csvContent = XLSX.utils.sheet_to_csv(ws)
  const blob = new Blob(['\uFEFF' + csvContent], { type: 'text/csv;charset=utf-8;' })
  const url = URL.createObjectURL(blob)
  const link = document.createElement('a')
  link.href = url
  link.download = l('BWS_Class_Participants_Template.csv', 'Templat_Peserta_Kelas_BWS.csv')
  document.body.appendChild(link)
  link.click()
  document.body.removeChild(link)
  URL.revokeObjectURL(url)
}

function normalizeColKey(key) {
  return String(key || '').toLowerCase().replace(/[^a-z0-9]/g, '')
}

async function processParticipantImportFile(file) {
  if (!file) return
  participantImportFileName.value = file.name
  participantImportError.value = ''
  participantImportParsed.value = []

  try {
    const XLSX = await import('xlsx')
    const buffer = await file.arrayBuffer()
    const wb = XLSX.read(buffer, { type: 'array' })
    const sheet = wb.Sheets[wb.SheetNames[0]]
    const rawObjects = XLSX.utils.sheet_to_json(sheet, { defval: '' })

    const mapped = []
    for (const raw of rawObjects) {
      const norm = {}
      Object.entries(raw).forEach(([k, v]) => {
        norm[normalizeColKey(k)] = v
      })

      const nik = String(norm.nik ?? norm.nip ?? norm.employeeid ?? '').trim()
      const rawName = String(norm.nama ?? norm.name ?? norm.namalengkap ?? norm.namapeserta ?? '').trim()
      if (!nik && !rawName) continue

      const matched = masterPegawai.value.find(
        k => (nik && String(k.nik).toLowerCase() === nik.toLowerCase()) ||
             (!nik && rawName && String(k.nama).toLowerCase() === rawName.toLowerCase())
      )

      const resolvedName = rawName || matched?.nama || nik
      const resolvedNik = nik || matched?.nik || '-'
      const resolvedDept = String(norm.divisiunitkerja ?? norm.workingunit ?? norm.unitkerja ?? norm.department ?? norm.divisi ?? '').trim() || matched?.departemen || 'Operations'
      const resolvedPos = String(norm.jabatan ?? norm.position ?? '').trim() || matched?.jabatan || 'Staff'
      const resolvedBranch = String(norm.kantorcabang ?? norm.branch ?? norm.office ?? '').trim() || matched?.kantor_cabang || 'Kantor Pusat'

      mapped.push({
        user_id: matched?.user_id || null,
        nik: resolvedNik,
        name: resolvedName,
        department: resolvedDept,
        position: resolvedPos,
        branch: resolvedBranch,
        matched_master: !!matched
      })
    }

    if (mapped.length === 0) {
      participantImportError.value = l(
        'No valid participant rows were found. Make sure NIK or Name column is filled.',
        'Tidak ditemukan baris peserta yang valid. Pastikan kolom NIK atau Nama telah diisi.'
      )
      return
    }

    participantImportParsed.value = mapped
  } catch (err) {
    participantImportError.value = err.message || l(
      'Failed to parse CSV / Excel file. Please use the provided template.',
      'Gagal membaca berkas CSV / Excel. Silakan gunakan templat yang tersedia.'
    )
  }
}

function handleParticipantFileChange(e) {
  const file = e.target?.files?.[0]
  try {
    if (file) processParticipantImportFile(file)
  } finally {
    if (e.target) e.target.value = ''
  }
}

function handleParticipantFileDrop(e) {
  const file = e.dataTransfer?.files?.[0]
  if (file) processParticipantImportFile(file)
}

function confirmParticipantImport() {
  if (participantImportParsed.value.length === 0) return

  if (participantImportMode.value === 'replace') {
    const seenKeys = new Set()
    const deduped = []
    participantImportParsed.value.forEach(p => {
      const nikKey = p.nik && p.nik !== '-' ? `nik:${String(p.nik).toLowerCase()}` : null
      const nameKey = `name:${String(p.name || '').toLowerCase()}`
      if ((nikKey && seenKeys.has(nikKey)) || (!nikKey && seenKeys.has(nameKey))) {
        return
      }
      if (nikKey) seenKeys.add(nikKey)
      seenKeys.add(nameKey)
      deduped.push({
        user_id: p.user_id,
        nik: p.nik,
        name: p.name,
        department: p.department,
        branch: p.branch,
        position: p.position
      })
    })
    form.value.enrolled_participants = deduped
  } else {
    participantImportParsed.value.forEach(p => {
      const exists = form.value.enrolled_participants.some(
        ep => (p.nik !== '-' && ep.nik === p.nik) || ep.name.toLowerCase() === p.name.toLowerCase()
      )
      if (!exists) {
        form.value.enrolled_participants.push({
          user_id: p.user_id,
          nik: p.nik,
          name: p.name,
          department: p.department,
          branch: p.branch,
          position: p.position
        })
      }
    })
  }
  showParticipantImportModal.value = false
}

// Master Pegawai Picker Logics
const picOptions = computed(() => {
  return masterPegawai.value.map(k => ({
    value: k.nama,
    label: k.nama,
    subLabel: `[${k.nik}] ${k.departemen || '-'} • ${k.jabatan || '-'}`
  }))
})

// Location Options from Master Ruang / Lokasi Diklat
const locationOptions = computed(() => {
  return masterLocations.value.map(loc => ({
    value: loc.name,
    label: loc.name,
    subLabel: `[${loc.code}] ${loc.building || '-'} (${loc.floor || '-'}) • ${l('Capacity:', 'Kapasitas:')} ${loc.capacity || '-'} ${l('seats', 'orang')}`
  }))
})

// Facilitator Options from Master Facilitator
const facilitatorOptions = computed(() => {
  return masterFacilitators.value.map(fac => ({
    value: fac.name,
    label: fac.name,
    subLabel: `[${fac.code}] ${fac.type}${fac.specialization ? ' • ' + fac.specialization : ''}`
  }))
})

const tnaSelectOptions = computed(() => [
  { value: null, label: l('-- All TNA Documents --', '-- Seluruh Dokumen TNA --') },
  ...displayedTnaList.value.map(tna => ({
    value: tna.id,
    label: `${tna.proposal_code || 'TNA-' + tna.year} (${l('Year', 'Tahun')} ${tna.year}) • ${tna.tna_status === 'Closed' ? l('Closed', 'Ditutup') : l('Active', 'Aktif')}`
  }))
])

const programSelectOptions = computed(() => [
  { value: '', label: l('-- Select Training Program --', '-- Pilih Program Pelatihan --') },
  ...filteredPrograms.value.map(p => ({
    value: p.id,
    label: `[${p.program_code}] ${p.title}`,
    subLabel: `${l('Budget:', 'Pagu:')} ${formatRupiah(p.total_budget)} • ${l('Target:', 'Target:')} ${p.target_participants_count || 0} ${l('Participants', 'Peserta')}`
  }))
])

const methodSelectOptions = computed(() => [
  { value: 'In-Classroom', label: l('In-Classroom', 'Tatap Muka (Kelas)') },
  { value: 'Virtual', label: l('Virtual Classroom (Zoom/Teams)', 'Kelas Virtual (Zoom/Teams)') },
  { value: 'Hybrid', label: l('Hybrid Learning', 'Pembelajaran Hibrida') },
  { value: 'E-Learning', label: l('ELAPSE E-Learning LMS', 'Pembelajaran Daring ELAPSE') }
])

const quickKaryawanOptions = computed(() => [
  { value: '', label: l('-- Select Employee --', '-- Pilih Pegawai --') },
  ...masterPegawai.value.map(k => ({
    value: k.karyawan_id,
    label: `[${k.nik}] ${k.nama}`,
    subLabel: `${k.departemen || '-'} (${k.jabatan || '-'}) ${isPegawaiEnrolled(k) ? l('• (Already Enrolled)', '• (Sudah Terdaftar)') : ''}`
  }))
])

const deptFilterOptions = computed(() => [
  { value: '', label: l('-- All Work Units --', '-- Seluruh Unit Kerja --') },
  ...uniquePegawaiDepts.value.map(d => ({ value: d, label: d }))
])

const uniquePegawaiDepts = computed(() => {
  const set = new Set()
  masterPegawai.value.forEach(k => {
    if (k.departemen) set.add(k.departemen)
  })
  return Array.from(set).sort()
})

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

function getOtherBatchForPegawai(k) {
  const hit = otherBatchEnrollments.value.find(e =>
    (e.nik && k.nik && e.nik.toLowerCase() === k.nik.toLowerCase()) ||
    (e.participant_name && k.nama && e.participant_name.toLowerCase() === k.nama.toLowerCase())
  )
  return hit ? (hit.batch_name || hit.class_code || l('Other Batch', 'Kelas Lain')) : null
}

function isPegawaiEnrolled(k) {
  const inCurrent = form.value.enrolled_participants.some(p =>
    (p.nik && k.nik && p.nik.toLowerCase() === k.nik.toLowerCase()) ||
    (p.name && k.nama && p.name.toLowerCase() === k.nama.toLowerCase())
  )
  return Boolean(inCurrent || getOtherBatchForPegawai(k))
}

function toggleSelectPegawai(k) {
  if (isPegawaiEnrolled(k)) return
  const id = k.karyawan_id
  const idx = selectedPegawaiIds.value.indexOf(id)
  if (idx >= 0) {
    selectedPegawaiIds.value.splice(idx, 1)
  } else {
    selectedPegawaiIds.value.push(id)
  }
}

function selectAllFilteredPegawai() {
  const available = filteredMasterPegawai.value.filter(k => !isPegawaiEnrolled(k))
  const allSelected = available.length > 0 && available.every(k => selectedPegawaiIds.value.includes(k.karyawan_id))
  if (allSelected) {
    selectedPegawaiIds.value = []
  } else {
    selectedPegawaiIds.value = available.map(k => k.karyawan_id)
  }
}

function addSelectedPegawaiToClass() {
  const selected = masterPegawai.value.filter(k => selectedPegawaiIds.value.includes(k.karyawan_id))
  selected.forEach(k => {
    if (!isPegawaiEnrolled(k)) {
      form.value.enrolled_participants.push({
        user_id: k.user?.id || k.karyawan_id,
        nik: k.nik,
        name: k.nama,
        department: k.departemen,
        branch: k.kantor_cabang || 'Kantor Pusat Sudirman',
        position: k.jabatan || 'Staff'
      })
    }
  })
  selectedPegawaiIds.value = []
  showPegawaiModal.value = false
}

function onQuickKaryawanSelected() {
  if (!selectedQuickKaryawanId.value) return
  const k = masterPegawai.value.find(item => String(item.karyawan_id) === String(selectedQuickKaryawanId.value))
  if (k) {
    newParticipant.value.nik = k.nik
    newParticipant.value.name = k.nama
    newParticipant.value.department = k.departemen
    newParticipant.value.position = k.jabatan
  }
}

function addQuickKaryawan() {
  if (!selectedQuickKaryawanId.value) return
  const k = masterPegawai.value.find(item => String(item.karyawan_id) === String(selectedQuickKaryawanId.value))
  if (k && !isPegawaiEnrolled(k)) {
    form.value.enrolled_participants.push({
      user_id: k.user?.id || k.karyawan_id,
      nik: k.nik,
      name: k.nama,
      department: k.departemen,
      branch: k.kantor_cabang || 'Kantor Pusat Sudirman',
      position: k.jabatan || 'Staff'
    })
  }
  selectedQuickKaryawanId.value = ''
  newParticipant.value = { nik: '', name: '', department: '', position: '' }
}

// Load data on Mount
async function loadData() {
  loadingInit.value = true
  try {
    const [resTna, resProg, resFac, resKaryawan, resLoc, resEvalMaster, resMaterials, resClassDetail] = await Promise.all([
      apiClient.get('/tna'),
      apiClient.get('/programs'),
      apiClient.get('/facilitators'),
      apiClient.get('/karyawan'),
      apiClient.get('/training-locations'),
      apiClient.get('/evaluation-questions').catch(() => ({ data: {} })),
      apiClient.get('/training-materials').catch(() => ({ data: { materials: [] } })),
      isEditMode.value ? apiClient.get(`/classes/${props.editClassId}`) : Promise.resolve(null)
    ])
    masterMaterials.value = resMaterials.data?.materials || []
    if (resEvalMaster.data?.categories?.length) {
      evalMasterCategories.value = resEvalMaster.data.categories
    }
    if (resEvalMaster.data?.questions?.length) {
      evalMasterQuestions.value = resEvalMaster.data.questions
    }
    if (!isEditMode.value && resEvalMaster.data?.questions?.length) {
      const activeQuestions = resEvalMaster.data.questions.filter(q => q.is_active && q.category?.is_active !== false)
      if (activeQuestions.length > 0) {
        form.value.evaluation_config = activeQuestions.map(q => ({
          id: q.id,
          code: q.code,
          category: q.category?.name_id || 'Materi',
          question_en: q.question_en,
          question_id: q.question_id,
          question: q.question_id,
          rating: 4
        }))
      }
    }
    tnaProposals.value = resTna.data.proposals || []
    allPrograms.value = resProg.data.programs || []
    masterFacilitators.value = resFac.data.facilitators || []
    masterPegawai.value = resKaryawan.data?.karyawans || []
    masterLocations.value = resLoc.data?.locations || []

    if (isEditMode.value && resClassDetail?.data) {
      const { data } = resClassDetail
      const c = data.class
      loadedClassDetail.value = c
      loadedClassStats.value = data.stats || {}
      otherBatchEnrollments.value = data.other_batch_enrollments || []
      loadedClassStatus.value = c.dual_control_status || 'APPROVED'
      form.value.tna_id = c.tna_proposal_id || c.program?.tna_proposal_id || null
      form.value.program_id = c.program_id
      form.value.class_code = c.class_code || ''
      form.value.pic_name = c.pic_name || (c.maker?.name || 'Staff HC')
      form.value.batch_name = c.batch_name || 'Batch 1'
      form.value.method = c.method || 'In-Classroom'
      form.value.start_date = c.start_date ? c.start_date.substring(0, 10) : ''
      form.value.end_date = c.end_date ? c.end_date.substring(0, 10) : ''
      form.value.daily_schedule = c.daily_schedule || '08:30 - 16:30 WIB'
      form.value.duration_hours = c.duration_hours ?? c.program?.duration_hours ?? 8
      form.value.duration_days = c.duration_days ?? calcInclusiveDays(form.value.start_date, form.value.end_date)
      form.value.location_or_url = c.location_or_url || 'Ruang 1'
      form.value.is_unlimited = Boolean(c.is_unlimited || c.program?.execution_type === 'OPEN_FOR_ALL')
      form.value.max_quota = form.value.is_unlimited ? null : (c.max_quota || 25)
      form.value.trainer_name = c.trainer_name || ''
      form.value.passing_grade = c.passing_grade || 70
      form.value.description = c.description || ''
      form.value.notes = c.notes || ''

      // Training Materials (carry day, material_code, facilitator, and uploaded module)
      if (c.sessions && c.sessions.length > 0) {
        form.value.sessions = mapApiSessionsToForm(c)
      } else if (c.program) {
        populateMaterialsFromProgram(c.program)
      } else {
        form.value.sessions = []
      }

      // Documents
      if (c.documents && Array.isArray(c.documents) && c.documents.length > 0) {
        form.value.documents = c.documents
      } else {
        form.value.documents = [
          { id: 1, label: 'File 1', name: 'Surat Undangan Pelatihan Resmi', file_name: '', file_path: '' },
          { id: 2, label: 'File 2', name: 'Kerangka Acuan Kerja (TOR)', file_name: '', file_path: '' }
        ]
      }

      // Photos
      if (c.documentation_photos && Array.isArray(c.documentation_photos) && c.documentation_photos.length > 0) {
        c.documentation_photos.forEach((cp, idx) => {
          if (form.value.documentation_photos[idx]) {
            form.value.documentation_photos[idx].file_name = cp.file_name || ''
            form.value.documentation_photos[idx].file_path = cp.file_path || ''
            if (cp.file_path && !form.value.documentation_photos[idx].preview_url) {
              fetchClassAttachmentBlobUrl(cp.file_path)
                .then(url => {
                  if (form.value.documentation_photos[idx]) {
                    form.value.documentation_photos[idx].preview_url = url
                  }
                })
                .catch(() => {})
            }
          }
        })
      }

      // Evaluation
      if (c.evaluation_config && Array.isArray(c.evaluation_config) && c.evaluation_config.length > 0) {
        form.value.evaluation_config = c.evaluation_config
      }

      // Enrollments
      if (c.enrollments && c.enrollments.length > 0) {
        form.value.enrolled_participants = c.enrollments.map(e => ({
          id: e.id,
          user_id: e.user_id,
          nik: e.nik,
          name: e.participant_name || e.user?.name || 'Peserta',
          department: e.department,
          branch: e.branch,
          position: e.position
        }))
      }
    } else {
      // Create mode defaults
      const randNum = String(Math.floor(100 + Math.random() * 900))
      form.value.class_code = `C26_${randNum}`

      // If initialProgramId given, sync TNA filter with that program's TNA (or clear if standalone)
      if (props.initialProgramId) {
        form.value.program_id = props.initialProgramId
        const initProg = allPrograms.value.find(p => Number(p.id) === Number(props.initialProgramId))
        form.value.tna_id = initProg?.tna_proposal_id || ''
      } else {
        const activeTna = activeTnaList.value[0] || tnaProposals.value[0]
        if (activeTna) {
          form.value.tna_id = activeTna.id
        }
        if (filteredPrograms.value.length > 0) {
          form.value.program_id = filteredPrograms.value[0].id
        }
      }

      onProgramSelected()

      // Default 2 documents
      form.value.documents = [
        { id: 1, label: `${l('File', 'Berkas')} 1`, name: l('Official Training Invitation Letter', 'Surat Undangan Pelatihan Resmi'), file_name: '', file_path: '' },
        { id: 2, label: `${l('File', 'Berkas')} 2`, name: l('Terms of Reference (TOR)', 'Kerangka Acuan Kerja (TOR)'), file_name: '', file_path: '' }
      ]

      if (form.value.sessions.length === 0) {
        generateDefaultMaterials()
      }
    }
  } catch (err) {
    feedback.value = { type: 'error', message: l('Failed to load class form data.', 'Gagal memuat data formulir kelas.') }
  } finally {
    loadingInit.value = false
  }
}

onMounted(() => {
  loadData()
})

// Submit Form
async function reloadLoadedClassDetail() {
  if (!isEditMode.value || !props.editClassId) return
  try {
    const { data } = await apiClient.get(`/classes/${props.editClassId}`)
    const c = data.class
    loadedClassDetail.value = c
    loadedClassStats.value = data.stats || {}
    otherBatchEnrollments.value = data.other_batch_enrollments || []
    if (c?.sessions) {
      form.value.sessions = mapApiSessionsToForm(c)
    }
    if (c?.enrollments) {
      form.value.enrolled_participants = c.enrollments.map(e => ({
        id: e.id,
        user_id: e.user_id,
        nik: e.nik,
        name: e.participant_name || e.user?.name || 'Peserta',
        department: e.department,
        branch: e.branch,
        position: e.position
      }))
    }
  } catch (err) {
    console.error('Failed to reload class detail:', err)
  }
}

async function submitForm() {
  if (!form.value.program_id) {
    activeTab.value = 'overview'
    feedback.value = { type: 'error', message: l('Please select a parent Training Program first.', 'Silakan pilih Program Pelatihan induk terlebih dahulu.') }
    window.scrollTo({ top: 0, behavior: 'smooth' })
    return
  }
  if (!form.value.batch_name) {
    activeTab.value = 'overview'
    feedback.value = { type: 'error', message: l('Class batch name is required (e.g. Batch 1).', 'Nama angkatan kelas wajib diisi (mis. Angkatan 1).') }
    window.scrollTo({ top: 0, behavior: 'smooth' })
    return
  }
  if (!form.value.pic_name) {
    activeTab.value = 'overview'
    feedback.value = { type: 'error', message: l('Class Coordinator PIC must be selected from Employee Master.', 'Penanggung Jawab Kelas wajib dipilih dari Master Pegawai.') }
    window.scrollTo({ top: 0, behavior: 'smooth' })
    return
  }
  if (!form.value.start_date || !form.value.end_date) {
    activeTab.value = 'overview'
    feedback.value = { type: 'error', message: l('Class start date and end date are required.', 'Tanggal mulai dan selesai kelas wajib diisi.') }
    window.scrollTo({ top: 0, behavior: 'smooth' })
    return
  }
  if (datePeriodViolation.value) {
    activeTab.value = 'overview'
    feedback.value = { type: 'error', message: l(datePeriodViolation.value.en, datePeriodViolation.value.id) }
    window.scrollTo({ top: 0, behavior: 'smooth' })
    return
  }

  const ok = await confirmAction({
    title: isEditMode.value ? l('Save Class Changes?', 'Simpan Perubahan Kelas?') : l('Save New Class?', 'Simpan Kelas Baru?'),
    message: l('Are you sure you want to save this training class data?', 'Apakah Anda yakin ingin menyimpan data kelas pelatihan ini?'),
    confirmText: l('Yes, Save', 'Ya, Simpan')
  })
  if (!ok) return
  if (!form.value.location_or_url) {
    activeTab.value = 'overview'
    feedback.value = { type: 'error', message: l('Location / Room must be selected from Room Master.', 'Lokasi / Ruangan kelas wajib dipilih dari Master Ruangan.') }
    window.scrollTo({ top: 0, behavior: 'smooth' })
    return
  }
  if (!form.value.trainer_name) {
    activeTab.value = 'overview'
    feedback.value = { type: 'error', message: l('Facilitator / Institution must be selected from Facilitator Master.', 'Fasilitator / Lembaga pelatihan wajib dipilih dari Master Fasilitator.') }
    window.scrollTo({ top: 0, behavior: 'smooth' })
    return
  }

  isSubmitting.value = true
  feedback.value = { type: '', message: '' }

  try {
    const instructorList = Array.from(
      new Set([
        ...form.value.sessions.map(s => s.trainer_name).filter(Boolean),
        ...(form.value.trainer_name ? [form.value.trainer_name] : [])
      ])
    ).slice(0, 15)

    const payload = {
      tna_proposal_id: form.value.tna_id,
      program_id: form.value.program_id,
      class_code: form.value.class_code,
      pic_name: form.value.pic_name,
      batch_name: form.value.batch_name,
      method: form.value.method,
      start_date: form.value.start_date,
      end_date: form.value.end_date,
      daily_schedule: form.value.daily_schedule,
      duration_hours: Number(form.value.duration_hours || 8),
      duration_days: parseInt(String(form.value.duration_days || 1), 10) || 1,
      location_or_url: form.value.location_or_url,
      max_quota: isOpenForAllClass.value ? null : form.value.max_quota,
      is_unlimited: isOpenForAllClass.value,
      trainer_name: form.value.trainer_name,
      instructors: instructorList,
      passing_grade: form.value.passing_grade || 70,
      description: form.value.description,
      notes: form.value.notes,
      auto_approve: true,
      sessions: form.value.sessions.map((s, idx) => ({
        id: s.id || undefined,
        session_number: idx + 1,
        training_material_id: s.training_material_id || null,
        material_code: s.material_code || `MAT-${String(idx + 1).padStart(3, '0')}`,
        session_name: s.topic || `Materi ${idx + 1}`,
        session_date: s.session_date || form.value.start_date,
        topic: s.topic,
        day: Math.max(1, parseInt(s.day ?? 1, 10) || 1),
        duration_hours: Number(s.duration_hours || 2),
        trainer_name: s.trainer_name || form.value.trainer_name,
        location_or_url: s.material_file_path || null,
        material_file_name: s.material_file_name || null
      })),
      documents: form.value.documents,
      documentation_photos: form.value.documentation_photos.map(p => ({
        photo_number: p.photo_number,
        name: p.name,
        file_name: p.file_name,
        file_path: p.file_path
      })),
      evaluation_config: form.value.evaluation_config,
      enrolled_participants: form.value.enrolled_participants
    }

    if (isEditMode.value) {
      await apiClient.put(`/classes/${props.editClassId}`, payload)
      await reloadLoadedClassDetail()
      feedback.value = { type: 'success', message: l('Class batch data has been saved.', 'Data kelas berhasil disimpan.') }
      window.scrollTo({ top: 0, behavior: 'smooth' })
    } else {
      await apiClient.post('/classes', payload)
      emit('created', l('Class batch has been opened!', 'Angkatan kelas berhasil dibuka!'))
    }
  } catch (err) {
    feedback.value = {
      type: 'error',
      message: err.response?.data?.message || l('Failed to save class data. Please check your entries.', 'Gagal menyimpan data kelas. Periksa kembali isian Anda.')
    }
    window.scrollTo({ top: 0, behavior: 'smooth' })
  } finally {
    isSubmitting.value = false
  }
}
</script>

<template>
  <div class="flex flex-col gap-6 w-full pb-20">

    <!-- Subpage Navigation Header (Aligned with View Details Layout) -->
    <SubpageHeader
      :back-label="$l('Back to Class List', 'Kembali ke Daftar Kelas')"
      :title="isEditMode ? (form.batch_name || $l(`Edit Class Batch: ${form.class_code}`, `Ubah Angkatan Kelas: ${form.class_code}`)) : $l('Create New Training Class Form', 'Formulir Buat Kelas Pelatihan Baru')"
      :subtitle="selectedProgram ? $l(`Program: ${selectedProgram.title || ''} • ${selectedProgram.category || ''} • Method: ${form.method || ''}`, `Program: ${selectedProgram.title || ''} • ${selectedProgram.category || ''} • Metode: ${form.method || ''}`) : $l('Banking training class configuration, TNA & program selection, session agenda, documents, photos, and evaluation', 'Pengaturan kelas diklat perbankan, pemilihan TNA & program, agenda materi, dokumen, dokumentasi foto, dan evaluasi')"
      :badge="form.class_code || (isEditMode ? $l('Edit Class Mode', 'Mode Ubah Kelas') : $l('Create Class Batch', 'Buat Angkatan Kelas'))"
      :status-badge="isEditMode ? (loadedClassStatus === 'APPROVED' ? $l('Edit Mode • Authorized', 'Mode Ubah • Terotorisasi') : $l('Edit Mode • Pending Checker', 'Mode Ubah • Menunggu Verifikator')) : undefined"
      :status-class="loadedClassStatus === 'APPROVED' ? 'bg-amber-50 text-amber-800 border-amber-200' : 'bg-amber-50 text-amber-700 border-amber-200'"
      @back="emit('back')"
    >
      <template #actions>
        <button
          type="button"
          :disabled="isSubmitting"
          @click="submitForm"
          class="px-4 py-2 rounded-full bg-[#0067AC] hover:bg-[#00558F] text-white text-xs font-bold transition flex items-center gap-1.5 shadow-sm cursor-pointer disabled:opacity-50"
        >
          <Save class="w-3.5 h-3.5" />
          <span>{{ isSubmitting ? $l('Saving...', 'Menyimpan...') : (isEditMode ? $l('Save Changes', 'Simpan Perubahan') : $l('Save Class', 'Simpan Kelas')) }}</span>
        </button>
      </template>
    </SubpageHeader>

    <!-- Loading State (Prevents empty-form flicker) -->
    <div v-if="loadingInit" class="bg-white rounded-3xl p-12 text-center border border-gray-100 shadow-2xs">
      <div class="inline-block animate-spin w-8 h-8 border-4 border-[#0067AC] border-t-transparent rounded-full mb-3"></div>
      <p class="text-xs text-gray-500 font-semibold">{{ $l('Loading class batch configuration and master data...', 'Memuat konfigurasi angkatan kelas dan data master...') }}</p>
    </div>

    <template v-else>
    <!-- KPI Ribbon & Tab Navigation Card (Matching View Details UI/UX) -->
    <div class="bg-white p-5 rounded-3xl border border-gray-100 shadow-2xs space-y-4">
      <!-- Metric KPI Ribbon Strip -->
      <div class="grid grid-cols-2 md:grid-cols-5 gap-3 text-xs">
        <div class="bg-blue-50/50 p-3 rounded-2xl border border-blue-100/60">
          <span class="text-[10px] text-gray-500 block font-medium">{{ $l('Participant Capacity', 'Kapasitas Peserta') }}</span>
          <span class="text-base font-extrabold text-[#002855]">
            {{ form.enrolled_participants.length }} / {{ isOpenForAllClass ? $l('Unlimited', 'Tanpa Batas') : `${form.max_quota || 0} ${$l('Seats', 'Kursi')}` }}
          </span>
        </div>

        <div class="bg-purple-50/50 p-3 rounded-2xl border border-purple-100/60">
          <span class="text-[10px] text-gray-500 block font-medium">{{ $l('Delivery Method', 'Metode Pelaksanaan') }}</span>
          <span class="text-base font-extrabold text-purple-800 truncate block">
            {{ form.method || 'In-Classroom' }}
          </span>
        </div>

        <div class="bg-emerald-50/50 p-3 rounded-2xl border border-emerald-100/60">
          <span class="text-[10px] text-gray-500 block font-medium">{{ $l('Duration & Days', 'Durasi & Hari') }}</span>
          <span class="text-base font-extrabold text-emerald-700 font-mono">
            {{ form.duration_days || 1 }} {{ $l('Days', 'Hari') }} • {{ form.duration_hours || 8 }} {{ $l('Hrs', 'Jam') }}
          </span>
        </div>

        <div class="bg-amber-50/50 p-3 rounded-2xl border border-amber-100/60">
          <span class="text-[10px] text-gray-500 block font-medium">{{ $l('Materials & Docs', 'Materi & Dokumen') }}</span>
          <span class="text-base font-extrabold text-amber-700 font-mono">
            {{ form.sessions.length }} {{ $l('Mat', 'Mat') }} • {{ form.documents.length }} {{ $l('Doc', 'Dok') }}
          </span>
        </div>

        <div class="bg-teal-50/50 p-3 rounded-2xl border border-teal-100/60">
          <span class="text-[10px] text-gray-500 block font-medium">{{ $l('Passing Grade', 'Nilai Lulus') }}</span>
          <span class="text-base font-extrabold text-teal-800 font-mono">
            {{ form.passing_grade || 70 }} / 100
          </span>
        </div>
      </div>

      <!-- Sub-Tab Navigation Header -->
      <div class="flex items-center gap-2 pt-2 border-t border-gray-100 overflow-x-auto">
        <button
          type="button"
          @click="activeTab = 'overview'"
          class="px-4 py-2 rounded-xl text-xs font-bold transition flex items-center gap-2 shrink-0 cursor-pointer"
          :class="activeTab === 'overview' ? 'bg-[#0067AC] text-white shadow-xs' : 'text-gray-600 hover:bg-gray-100'"
        >
          <BookOpen class="w-3.5 h-3.5" />
          <span>{{ $l('Overview & Class Info', 'Ikhtisar & Info Kelas') }}</span>
        </button>

        <button
          type="button"
          @click="activeTab = 'materials'"
          class="px-4 py-2 rounded-xl text-xs font-bold transition flex items-center gap-2 shrink-0 cursor-pointer"
          :class="activeTab === 'materials' ? 'bg-[#0067AC] text-white shadow-xs' : 'text-gray-600 hover:bg-gray-100'"
        >
          <FileText class="w-3.5 h-3.5" />
          <span>{{ $l('Materials & Documents', 'Materi & Dokumen') }}</span>
          <span class="px-1.5 py-0.2 rounded-full text-[10px]" :class="activeTab === 'materials' ? 'bg-white/20 text-white' : 'bg-gray-200 text-gray-700'">
            {{ form.sessions.length }}
          </span>
        </button>

        <button
          type="button"
          @click="activeTab = 'evaluation'"
          class="px-4 py-2 rounded-xl text-xs font-bold transition flex items-center gap-2 shrink-0 cursor-pointer"
          :class="activeTab === 'evaluation' ? 'bg-[#0067AC] text-white shadow-xs' : 'text-gray-600 hover:bg-gray-100'"
        >
          <Award class="w-3.5 h-3.5" />
          <span>{{ $l('Class Evaluation & Exams', 'Evaluasi Kelas') }}</span>
          <span class="px-1.5 py-0.2 rounded-full text-[10px]" :class="activeTab === 'evaluation' ? 'bg-white/20 text-white' : 'bg-gray-200 text-gray-700'">
            {{ $l('Pass:', 'Lulus:') }} {{ form.passing_grade || 70 }}
          </span>
        </button>

        <button
          type="button"
          @click="activeTab = 'documentation'"
          class="px-4 py-2 rounded-xl text-xs font-bold transition flex items-center gap-2 shrink-0 cursor-pointer"
          :class="activeTab === 'documentation' ? 'bg-[#0067AC] text-white shadow-xs' : 'text-gray-600 hover:bg-gray-100'"
        >
          <Image class="w-3.5 h-3.5" />
          <span>{{ $l('Documentation Photos', 'Dokumentasi Foto') }}</span>
          <span class="px-1.5 py-0.2 rounded-full text-[10px]" :class="activeTab === 'documentation' ? 'bg-white/20 text-white' : 'bg-gray-200 text-gray-700'">
            {{ uploadedPhotosCount }}/10
          </span>
        </button>

        <button
          type="button"
          @click="activeTab = 'roster'"
          class="px-4 py-2 rounded-xl text-xs font-bold transition flex items-center gap-2 shrink-0 cursor-pointer"
          :class="activeTab === 'roster' ? 'bg-[#0067AC] text-white shadow-xs' : 'text-gray-600 hover:bg-gray-100'"
        >
          <Users class="w-3.5 h-3.5" />
          <span>{{ $l('Participant Roster', 'Daftar Peserta') }}</span>
          <span class="px-1.5 py-0.2 rounded-full text-[10px]" :class="activeTab === 'roster' ? 'bg-white/20 text-white' : 'bg-gray-200 text-gray-700'">
            {{ form.enrolled_participants.length }}
          </span>
        </button>

        <button
          v-if="isEditMode"
          type="button"
          @click="activeTab = 'attendance'"
          class="px-4 py-2 rounded-xl text-xs font-bold transition flex items-center gap-2 shrink-0 cursor-pointer"
          :class="activeTab === 'attendance' ? 'bg-[#0067AC] text-white shadow-xs' : 'text-gray-600 hover:bg-gray-100'"
        >
          <Clock class="w-3.5 h-3.5" />
          <span>{{ $l('Attendance (Absen)', 'Absen / Presensi') }}</span>
          <span class="px-1.5 py-0.2 rounded-full text-[10px]" :class="activeTab === 'attendance' ? 'bg-white/20 text-white' : 'bg-gray-200 text-gray-700'">
            {{ loadedClassDetail?.enrollments?.length ?? form.enrolled_participants.length }}
          </span>
        </button>
      </div>
    </div>

    <!-- Feedback Message Banner -->
    <div
      v-if="feedback.message"
      :class="[
        'p-4 rounded-2xl flex items-center gap-3 text-xs font-semibold shadow-2xs border transition',
        feedback.type === 'error' ? 'bg-rose-50 text-rose-800 border-rose-200' : 'bg-emerald-50 text-emerald-800 border-emerald-200'
      ]"
    >
      <CheckCircle2 v-if="feedback.type !== 'error'" class="w-5 h-5 text-emerald-600 shrink-0" />
      <AlertCircle v-else class="w-5 h-5 text-rose-600 shrink-0" />
      <span>{{ feedback.message }}</span>
    </div>

    <!-- MAIN FORM BODY -->
    <form @submit.prevent="submitForm" class="flex flex-col gap-6">

      <!-- ========================================== -->
      <!-- TAB 1: OVERVIEW & CORE CLASS INFO          -->
      <!-- ========================================== -->
      <div v-show="activeTab === 'overview'" class="flex flex-col gap-6">

      <!-- ========================================== -->
      <!-- SECTION 1: PILIH TNA & PROGRAM KERJA INDUK -->
      <!-- ========================================== -->
      <div class="bg-white rounded-3xl p-6 border border-gray-100 shadow-2xs flex flex-col gap-5">
        
        <!-- TNA Selection Banner -->
        <div class="p-4 rounded-2xl bg-gradient-to-r from-blue-50/80 via-indigo-50/40 to-white border border-blue-100 flex flex-col md:flex-row items-start md:items-center justify-between gap-4">
          <div class="flex items-center gap-3">
            <div class="w-10 h-10 rounded-2xl bg-[#0067AC] text-white flex items-center justify-center font-bold shadow-xs shrink-0">
              <FileCheck2 class="w-5 h-5" />
            </div>
            <div>
              <div class="flex items-center gap-2">
                <span class="text-xs font-extrabold text-gray-900 uppercase tracking-wider">{{ $l('Select Active TNA', 'Pilih TNA Aktif') }}</span>
                <span class="text-[10px] font-bold px-2 py-0.5 rounded-full bg-emerald-100 text-emerald-800 border border-emerald-300 flex items-center gap-1">
                  <span class="w-1.5 h-1.5 rounded-full bg-emerald-500 animate-pulse"></span>
                  <span>{{ $l('Active TNA', 'TNA Aktif') }}</span>
                </span>
              </div>
              <p class="text-[11px] text-gray-600 mt-0.5">
                {{ $l('Select an active TNA proposal to filter available training work programs.', 'Pilih usulan TNA aktif untuk memfilter program kerja diklat yang tersedia.') }}
              </p>
            </div>
          </div>

          <div class="w-full md:w-80 shrink-0">
            <AppSearchableSelect
              v-model="form.tna_id"
              :options="tnaSelectOptions"
              :placeholder="$l('-- All TNA Documents --', '-- Seluruh Dokumen TNA --')"
              :search-placeholder="$l('Search TNA number or year...', 'Cari nomor atau tahun TNA...')"
              input-class="bg-white text-xs font-bold text-gray-900 py-2.5 border-2 border-blue-300 shadow-2xs"
              @change="onTnaChange"
            />
          </div>
        </div>

        <!-- Program Induction (1 Program bisa untuk beberapa kelas) -->
        <div class="flex flex-col gap-3">
          <div class="flex items-center justify-between flex-wrap gap-2">
            <label class="block text-xs font-bold text-gray-800 uppercase tracking-wider">
              {{ $l('Parent Training Program (Work Plan)', 'Program Pelatihan Induk (Rencana Kerja)') }} <span class="text-rose-500">*</span>
            </label>
            <span class="text-[11px] text-[#0067AC] font-bold bg-blue-50 px-2.5 py-1 rounded-full border border-blue-200">
              {{ $l('1 Program Supports Multiple Class Batches', '1 Program Dapat Memiliki Banyak Angkatan Kelas') }}
            </span>
          </div>

          <div>
            <AppSearchableSelect
              v-model="form.program_id"
              :options="programSelectOptions"
              :placeholder="$l('-- Select Training Program --', '-- Pilih Program Pelatihan --')"
              :search-placeholder="$l('Search program code or title...', 'Cari kode atau judul program pelatihan...')"
              input-class="bg-white text-xs font-bold text-gray-900 py-3 border-gray-300 shadow-2xs"
              @change="onProgramSelected"
            />
          </div>

          <!-- Highlight Preview Selected Program -->
          <div
            v-if="selectedProgram"
            class="p-4 rounded-2xl bg-slate-50 border border-slate-200 flex flex-col md:flex-row items-start md:items-center justify-between gap-3 text-xs"
          >
            <div class="flex flex-col gap-1">
              <div class="flex items-center gap-2">
                <span class="font-mono font-extrabold text-[#0067AC] bg-blue-100/70 px-2.5 py-0.5 rounded-md">
                  {{ selectedProgram.program_code }}
                </span>
                <span class="text-gray-400">•</span>
                <span class="font-bold text-gray-800">{{ selectedProgram.category }}</span>
                <span class="text-gray-400">•</span>
                <span class="text-gray-600 font-semibold">{{ $l('Year', 'Tahun') }} {{ selectedProgram.year }}</span>
              </div>
              <h4 class="font-extrabold text-sm text-gray-900">{{ selectedProgram.title }}</h4>
              <p class="text-[11px] text-gray-500 line-clamp-1">
                {{ $l('Initiating Unit:', 'Unit Pengusul:') }} {{ selectedProgram.unit_initiator || selectedProgram.department }} &bull; {{ $l('Reference Location:', 'Lokasi Rujukan:') }} {{ selectedProgram.location || '-' }}
              </p>
            </div>

            <div class="flex items-center gap-4 bg-white p-3 rounded-xl border border-gray-200 shrink-0">
              <div class="text-center px-2">
                <span class="text-[10px] text-gray-400 block font-bold uppercase">{{ $l('Registered Batches', 'Angkatan Terdaftar') }}</span>
                <span class="text-sm font-black text-[#0067AC]">
                  {{ selectedProgram.classes_count || selectedProgram.classes?.length || 1 }} {{ $l('Batch', 'Angkatan') }}
                </span>
              </div>
              <div class="h-6 w-px bg-gray-200"></div>
              <div class="text-center px-2">
                <span class="text-[10px] text-gray-400 block font-bold uppercase">{{ $l('Passing Grade', 'Nilai Lulus') }}</span>
                <span class="text-sm font-black text-emerald-600">
                  {{ selectedProgram.passing_grade || 70 }} / 100
                </span>
              </div>
            </div>
          </div>
        </div>

      </div>

      <!-- ========================================== -->
      <!-- SECTION 2: INFORMASI KELAS (SS2 WIREFRAME) -->
      <!-- ========================================== -->
      <div class="bg-white rounded-3xl p-6 border border-gray-100 shadow-2xs flex flex-col gap-5">
        <div class="flex items-center gap-2.5 pb-3 border-b border-gray-100">
          <div class="w-9 h-9 rounded-2xl bg-blue-50 text-[#0067AC] flex items-center justify-center font-bold">
            <Presentation class="w-5 h-5" />
          </div>
          <div>
            <h3 class="text-sm font-extrabold text-gray-900">{{ $l('Core Class Information', 'Informasi Pokok Kelas') }}</h3>
            <p class="text-[11px] text-gray-500">{{ $l('Batch parameters, coordinator PIC, schedule, location, and instructor', 'Parameter angkatan, penanggung jawab, jadwal, lokasi, dan pengajar') }}</p>
          </div>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-5 text-xs">
          
          <!-- Class ID (e.g. C26_001 / C24_001) -->
          <div>
            <label class="block font-bold text-gray-700 uppercase tracking-wider mb-1.5 flex items-center justify-between">
              <span>{{ $l('Class ID', 'Kode Kelas') }}</span>
              <span class="text-[10px] text-[#0067AC] font-mono font-bold">{{ $l('Unique Code', 'Kode Unik') }}</span>
            </label>
            <input
              v-model="form.class_code"
              type="text"
              required
              placeholder="e.g. C26_001"
              class="w-full bg-white text-xs font-mono font-bold text-[#0067AC] rounded-xl px-3.5 py-2.5 border border-gray-300 focus:border-[#0067AC] focus:outline-none transition shadow-2xs"
            />
          </div>

          <!-- PIC Name (Koordinator Kelas - Master Pegawai) -->
          <div>
            <label class="block font-bold text-gray-700 uppercase tracking-wider mb-1.5 flex items-center justify-between">
              <span>{{ $l('Coordinator PIC Name', 'Nama Penanggung Jawab') }} <span class="text-rose-500">*</span></span>
              <span class="text-[10px] text-[#0067AC] font-medium font-mono">{{ $l('Employee Master', 'Master Pegawai') }}</span>
            </label>
            <AppSearchableSelect
              v-model="form.pic_name"
              :options="picOptions"
              :placeholder="$l('-- Select Coordinator PIC --', '-- Pilih Penanggung Jawab --')"
              :search-placeholder="$l('Search name, NIK, unit, or position...', 'Cari nama, NIK, unit, atau jabatan...')"
              input-class="bg-white font-bold text-gray-900 py-2.5 border-gray-300 shadow-2xs"
            />
          </div>

          <!-- Batch (e.g. Batch 1 / Batch 2) -->
          <div>
            <label class="block font-bold text-gray-700 uppercase tracking-wider mb-1.5">
              {{ $l('Execution Batch', 'Angkatan Pelaksanaan') }} <span class="text-rose-500">*</span>
            </label>
            <input
              v-model="form.batch_name"
              type="text"
              required
              :placeholder="$l('e.g. Batch 1', 'mis. Angkatan 1')"
              class="w-full bg-white text-xs font-bold text-gray-900 rounded-xl px-3.5 py-2.5 border border-gray-300 focus:border-[#0067AC] focus:outline-none transition shadow-2xs"
            />
          </div>

          <!-- Start Date -->
          <div>
            <label class="block font-bold text-gray-700 uppercase tracking-wider mb-1.5">
              {{ $l('Start Date', 'Tanggal Mulai') }} <span class="text-rose-500">*</span>
            </label>
            <input
              v-model="form.start_date"
              :min="programPeriodStart || undefined"
              :max="programPeriodEnd || undefined"
              @change="onDatesChanged"
              type="date"
              required
              class="w-full bg-white text-xs font-mono rounded-xl px-3.5 py-2.5 border focus:border-[#0067AC] focus:outline-none transition shadow-2xs"
              :class="datePeriodViolation ? 'border-rose-500 bg-rose-50/40 text-rose-900' : 'border-gray-300 text-gray-900'"
            />
          </div>

          <!-- End Date -->
          <div>
            <label class="block font-bold text-gray-700 uppercase tracking-wider mb-1.5">
              {{ $l('End Date', 'Tanggal Selesai') }} <span class="text-rose-500">*</span>
            </label>
            <input
              v-model="form.end_date"
              :min="form.start_date || programPeriodStart || undefined"
              :max="programPeriodEnd || undefined"
              @change="onDatesChanged"
              type="date"
              required
              class="w-full bg-white text-xs font-mono rounded-xl px-3.5 py-2.5 border focus:border-[#0067AC] focus:outline-none transition shadow-2xs"
              :class="datePeriodViolation ? 'border-rose-500 bg-rose-50/40 text-rose-900' : 'border-gray-300 text-gray-900'"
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
                `Allowed Program Date Period: ${programPeriodStart || '...'} to ${programPeriodEnd || '...'}`,
                `Batas Date Period Program: ${programPeriodStart || '...'} s.d. ${programPeriodEnd || '...'}`
              ) }}
            </span>
          </div>

          <!-- Daily Schedule -->
          <div>
            <label class="block font-bold text-gray-700 uppercase tracking-wider mb-1.5">
              {{ $l('Daily Schedule', 'Jam Pelaksanaan') }}
            </label>
            <input
              v-model="form.daily_schedule"
              type="text"
              placeholder="08:30 - 16:30 WIB"
              class="w-full bg-white text-xs font-mono font-semibold text-gray-900 rounded-xl px-3.5 py-2.5 border border-gray-300 focus:border-[#0067AC] focus:outline-none transition shadow-2xs"
            />
          </div>

          <!-- Duration (Hours) -->
          <div>
            <label class="block font-bold text-gray-700 uppercase tracking-wider mb-1.5">
              {{ $l('Duration (Hours)', 'Durasi (Jam)') }} <span class="text-rose-500">*</span>
            </label>
            <div class="relative">
              <input
                v-model.number="form.duration_hours"
                type="number"
                min="0.5"
                max="1000"
                step="0.5"
                class="w-full bg-white text-xs font-mono font-bold text-[#0067AC] rounded-xl pl-3.5 pr-16 py-2.5 border border-gray-300 focus:border-[#0067AC] focus:outline-none transition shadow-2xs"
              />
              <span class="absolute right-3.5 top-1/2 -translate-y-1/2 text-[11px] font-bold text-gray-400 pointer-events-none">{{ $l('Hours', 'Jam') }}</span>
            </div>
          </div>

          <!-- Total Days (Day) -->
          <div>
            <label class="block font-bold text-gray-700 uppercase tracking-wider mb-1.5">
              {{ $l('Total Days (Day)', 'Jumlah Hari (Day)') }} <span class="text-rose-500">*</span>
            </label>
            <div class="relative">
              <input
                v-model.number="form.duration_days"
                type="number"
                min="1"
                max="365"
                step="1"
                class="w-full bg-white text-xs font-mono font-bold text-gray-900 rounded-xl pl-3.5 pr-14 py-2.5 border border-gray-300 focus:border-[#0067AC] focus:outline-none transition shadow-2xs"
              />
              <span class="absolute right-3.5 top-1/2 -translate-y-1/2 text-[11px] font-bold text-gray-400 pointer-events-none">{{ $l('Days', 'Hari') }}</span>
            </div>
          </div>

          <!-- Passing Grade -->
          <div>
            <label class="block font-bold text-gray-700 uppercase tracking-wider mb-1.5">
              {{ $l('Passing Grade', 'Nilai Kelulusan Minimal') }}
            </label>
            <input
              v-model.number="form.passing_grade"
              type="number"
              min="0"
              max="100"
              class="w-full bg-white text-xs font-mono font-bold text-emerald-700 rounded-xl px-3.5 py-2.5 border border-gray-300 focus:border-[#0067AC] focus:outline-none transition shadow-2xs"
            />
          </div>

          <!-- Location / Ruang (Master Ruangan) -->
          <div>
            <label class="block font-bold text-gray-700 uppercase tracking-wider mb-1.5 flex items-center justify-between">
              <span>{{ $l('Location / Room', 'Lokasi / Ruangan') }} <span class="text-rose-500">*</span></span>
              <span class="text-[10px] text-[#0067AC] font-medium font-mono">{{ $l('Room Master', 'Master Ruangan') }}</span>
            </label>
            <AppSearchableSelect
              v-model="form.location_or_url"
              :options="locationOptions"
              :placeholder="$l('-- Select Room / Location from Master --', '-- Pilih Ruangan / Lokasi dari Data Master --')"
              :search-placeholder="$l('Search room name, code, building, or type...', 'Cari nama ruang, kode, gedung, atau tipe...')"
              input-class="bg-white font-bold text-gray-900 py-2.5 border-gray-300 shadow-2xs"
            />
          </div>

          <!-- Facilitator / Lembaga (Master Facilitator) -->
          <div>
            <label class="block font-bold text-gray-700 uppercase tracking-wider mb-1.5 flex items-center justify-between">
              <span>{{ $l('Facilitator / Institution', 'Fasilitator / Lembaga') }} <span class="text-rose-500">*</span></span>
              <span class="text-[10px] text-[#0067AC] font-medium font-mono">{{ $l('Facilitator Master', 'Master Fasilitator') }}</span>
            </label>
            <AppSearchableSelect
              v-model="form.trainer_name"
              :options="facilitatorOptions"
              :placeholder="$l('-- Select Facilitator from Master --', '-- Pilih Fasilitator dari Data Master --')"
              :search-placeholder="$l('Search name, code, type, or specialization...', 'Cari nama, kode, tipe, atau spesialisasi...')"
              input-class="bg-white font-bold text-gray-900 py-2.5 border-gray-300 shadow-2xs"
            />
          </div>

          <!-- Metode Diklat -->
          <div>
            <label class="block font-bold text-gray-700 uppercase tracking-wider mb-1.5">{{ $l('Training Method', 'Metode Pelatihan') }}</label>
            <AppSearchableSelect
              v-model="form.method"
              :options="methodSelectOptions"
              :placeholder="$l('-- Select Training Method --', '-- Pilih Metode Pelatihan --')"
              :search-placeholder="$l('Search training method...', 'Cari metode pelatihan...')"
              input-class="bg-white font-semibold text-gray-900 py-2.5 border-gray-300 shadow-2xs"
            />
          </div>

          <!-- Kuota Peserta -->
          <div>
            <label class="block font-bold text-gray-700 uppercase tracking-wider mb-1.5">{{ $l('Class Quota Capacity', 'Kapasitas Kuota Kelas') }}</label>
            <div
              v-if="isOpenForAllClass"
              class="w-full bg-emerald-50 text-xs font-bold text-emerald-700 rounded-xl px-3.5 py-2.5 border border-emerald-200"
            >
              {{ $l('Unlimited (Open for All Program)', 'Tanpa Batas / Unlimited (Program Open for All)') }}
            </div>
            <input
              v-else
              v-model.number="form.max_quota"
              type="number"
              min="1"
              max="5000"
              class="w-full bg-white text-xs font-semibold text-gray-900 rounded-xl px-3.5 py-2.5 border border-gray-300 focus:border-[#0067AC] focus:outline-none transition shadow-2xs"
            />
          </div>

        </div>
      </div>

      </div><!-- END TAB 1: OVERVIEW & CORE CLASS INFO -->

      <!-- ========================================== -->
      <!-- TAB 2: MATERIALS & DOCUMENTS               -->
      <!-- ========================================== -->
      <div v-show="activeTab === 'materials'" class="flex flex-col gap-6">

      <!-- ========================================== -->
      <!-- SECTION 3: TRAINING MATERIALS              -->
      <!-- ========================================== -->
      <div class="bg-white rounded-3xl p-6 border border-gray-100 shadow-2xs flex flex-col gap-4">
        <div class="flex items-center justify-between flex-wrap gap-2 pb-3 border-b border-gray-100">
          <div class="flex items-center gap-2.5">
            <div class="w-9 h-9 rounded-2xl bg-sky-50 text-[#0067AC] flex items-center justify-center font-bold">
              <BookOpen class="w-5 h-5" />
            </div>
            <div>
              <h3 class="text-sm font-extrabold text-gray-900">{{ $l('Training Materials', 'Materi Pelatihan') }}</h3>
              <p class="text-[11px] text-gray-500">
                {{ isOpenForAllClass
                  ? $l('Open for All program — materials are customizable independently per class (date, hours, facilitator, and module).', 'Program Open for All — materi dapat dibedakan dan dikustomisasi mandiri per kelas (tanggal, jam, fasilitator, dan modul).')
                  : $l('Material, Day, Facilitator, and Module uploads sync two-way with parent Program & all batches (each batch keeps its own Date & Hours).', 'Materi, Hari, Fasilitator & unggah Modul tersinkron otomatis ke Program & semua batch lain (Tanggal & Jam tetap per batch).')
                }}
              </p>
            </div>
          </div>

          <div class="flex items-center gap-2">
            <span class="px-3 py-1.5 rounded-full bg-blue-50 text-[#0067AC] text-[11px] font-bold border border-blue-100">
              {{ form.sessions.length }} {{ $l('Materials', 'Materi') }}
            </span>
            <button
              type="button"
              @click="addMaterialRow"
              class="px-3.5 py-1.5 bg-[#0067AC] hover:bg-[#00558F] text-white rounded-xl text-xs font-bold shadow-xs transition flex items-center gap-1.5 cursor-pointer"
            >
              <Plus class="w-3.5 h-3.5" />
              <span>{{ $l('Add Material', 'Tambah Materi') }}</span>
            </button>
          </div>
        </div>

        <div class="overflow-x-auto lg:overflow-visible rounded-2xl border border-gray-100">
          <table class="w-full text-left border-collapse text-xs">
            <thead>
              <tr class="bg-gray-50 text-[11px] font-extrabold text-gray-600 uppercase tracking-wider border-b border-gray-200">
                <th class="py-3 px-2 w-10 text-center">No</th>
                <th class="py-3 px-2 w-28">{{ $l('Code', 'Kode') }}</th>
                <th class="py-3 px-2.5 min-w-[200px]">{{ $l('Material (Topic)', 'Materi (Topik)') }}</th>
                <th class="py-3 px-2 w-20 text-center">{{ $l('Day', 'Hari') }}</th>
                <th class="py-3 px-2.5 w-36">{{ $l('Date', 'Tanggal') }}</th>
                <th class="py-3 px-2 w-16 text-center">{{ $l('Hours', 'Jam') }}</th>
                <th class="py-3 px-2.5 min-w-[180px]">{{ $l('Facilitator', 'Fasilitator') }}</th>
                <th class="py-3 px-2.5 w-52">{{ $l('Module', 'Modul') }}</th>
                <th class="py-3 px-2 w-12 text-center">{{ $l('Act', 'Aksi') }}</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
              <tr v-if="form.sessions.length === 0">
                <td colspan="9" class="py-8 text-center text-gray-400 font-semibold">
                  {{ $l('No materials added yet. Click "Add Material" above or add in the Program menu.', 'Belum ada materi. Klik "Tambah Materi" di atas atau tambahkan di menu Program.') }}
                </td>
              </tr>
              <tr
                v-for="(item, idx) in form.sessions"
                :key="idx"
                class="hover:bg-blue-50/20 transition"
              >
                <td class="py-2.5 px-2 text-center font-mono font-bold text-gray-500">
                  {{ idx + 1 }}
                </td>

                <td class="py-2.5 px-2">
                  <input
                    v-model="item.material_code"
                    type="text"
                    :placeholder="`MAT-${String(idx + 1).padStart(3, '0')}`"
                    class="w-full bg-white rounded-xl px-2.5 py-1.5 border border-gray-300 font-mono font-bold text-[#0067AC] text-[11px] focus:border-[#0067AC] focus:outline-none"
                  />
                </td>

                <td class="py-2.5 px-2.5">
                  <AppSearchableSelect
                    :model-value="item.training_material_id ? item.training_material_id : (item.topic || '')"
                    :options="materialOptions"
                    allow-custom
                    :custom-action-label="$l('Use material title', 'Gunakan nama materi')"
                    :placeholder="$l('-- Select or Type Material --', '-- Pilih atau Ketik Materi --')"
                    :search-placeholder="$l('Search or type material title...', 'Cari atau ketik judul materi...')"
                    input-class="bg-white border-gray-300 text-xs font-semibold text-gray-900 py-1.5"
                    @update:model-value="onMaterialSelected(item, $event)"
                  />
                </td>

                <td class="py-2.5 px-2 text-center">
                  <input
                    v-model.number="item.day"
                    type="number"
                    step="1"
                    min="1"
                    inputmode="numeric"
                    @keydown="sanitizeDayKeydown"
                    @blur="normalizeDayValue(item)"
                    class="w-16 bg-white rounded-xl px-2 py-1.5 border border-gray-300 text-center font-mono font-bold text-gray-900 focus:border-[#0067AC] focus:outline-none"
                  />
                </td>

                <td class="py-2.5 px-2.5">
                  <input
                    v-model="item.session_date"
                    type="date"
                    class="w-full bg-white rounded-xl px-2 py-1.5 border border-gray-300 text-[11px] font-semibold text-gray-900 focus:border-[#0067AC] focus:outline-none"
                  />
                </td>

                <td class="py-2.5 px-2 text-center">
                  <input
                    v-model.number="item.duration_hours"
                    type="number"
                    min="0.5"
                    step="0.5"
                    max="24"
                    class="w-14 bg-white rounded-xl px-2 py-1.5 border border-gray-300 text-center font-semibold text-gray-900 focus:border-[#0067AC] focus:outline-none"
                  />
                </td>

                <td class="py-2.5 px-2.5">
                  <AppSearchableSelect
                    v-model="item.trainer_name"
                    :options="facilitatorOptions"
                    allow-custom
                    :custom-action-label="$l('Use facilitator name', 'Gunakan nama fasilitator')"
                    :placeholder="$l('-- Select Facilitator --', '-- Pilih Fasilitator --')"
                    :search-placeholder="$l('Search facilitator...', 'Cari fasilitator...')"
                    input-class="bg-white border-gray-300 text-xs font-semibold text-gray-900 py-1.5"
                  />
                </td>

                <td class="py-2.5 px-2.5">
                  <div class="flex items-center gap-1.5 flex-wrap">
                    <label class="px-2.5 py-1.5 bg-blue-50 hover:bg-blue-100 text-[#0067AC] rounded-lg text-[11px] font-bold cursor-pointer transition shrink-0 flex items-center gap-1 border border-blue-200">
                      <Upload class="w-3 h-3" />
                      <span>{{ $l('Upload', 'Unggah') }}</span>
                      <input
                        type="file"
                        class="hidden"
                        @change="handleMaterialFileUpload($event, item)"
                      />
                    </label>
                    <button
                      v-if="item.material_file_path && (String(item.material_file_path).includes('attachments') || String(item.material_file_path).startsWith('http'))"
                      type="button"
                      @click="handleAttachmentDownload(item.material_file_path, item.material_file_name)"
                      class="px-2 py-1.5 bg-emerald-50 hover:bg-emerald-100 text-emerald-700 rounded-lg text-[11px] font-bold cursor-pointer transition shrink-0 flex items-center gap-1 border border-emerald-200"
                      :title="$l('Download Module File', 'Unduh Berkas Modul')"
                    >
                      <Download class="w-3 h-3" />
                    </button>
                    <button
                      v-if="item.material_file_path"
                      type="button"
                      @click="clearMaterialFile(item)"
                      class="p-1 text-gray-400 hover:text-rose-600 rounded transition cursor-pointer shrink-0"
                      :title="$l('Remove Module File', 'Hapus Berkas Modul')"
                    >
                      <X class="w-3 h-3" />
                    </button>
                    <span
                      class="text-[11px] truncate max-w-[100px] text-gray-600 font-medium"
                      :title="item.material_file_name || $l('No module file yet', 'Belum ada berkas modul')"
                    >
                      {{ item.material_file_name || '-' }}
                    </span>
                  </div>
                </td>

                <td class="py-2.5 px-2 text-center">
                  <button
                    type="button"
                    @click="removeMaterialRow(idx)"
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

      <!-- ========================================== -->
      <!-- SECTION 4: DOCUMENT (SS2 WIREFRAME)        -->
      <!-- ========================================== -->
      <div class="bg-white rounded-3xl p-6 border border-gray-100 shadow-2xs flex flex-col gap-4">
        <div class="flex items-center justify-between flex-wrap gap-2 pb-3 border-b border-gray-100">
          <div class="flex items-center gap-2.5">
            <div class="w-9 h-9 rounded-2xl bg-indigo-50 text-indigo-700 flex items-center justify-center font-bold">
              <FileText class="w-5 h-5" />
            </div>
            <div>
              <h3 class="text-sm font-extrabold text-gray-900">{{ $l('Supporting Documents', 'Dokumen Pendukung') }}</h3>
              <p class="text-[11px] text-gray-500">{{ $l('Upload official delivery documents (Invitation Letter, TOR, Rundown, Attendance Sheet)', 'Unggah dokumen resmi pelaksanaan (Surat Undangan, KAK/TOR, Susunan Acara, Presensi)') }}</p>
            </div>
          </div>

          <button
            type="button"
            @click="addDocumentRow"
            class="px-3.5 py-2 bg-[#0067AC] hover:bg-[#00558F] text-white text-xs font-bold rounded-xl shadow-xs transition flex items-center gap-1.5 cursor-pointer"
          >
            <Plus class="w-3.5 h-3.5" />
            <span>{{ $l('Add Document', 'Tambah Dokumen') }}</span>
          </button>
        </div>

        <!-- Table Document -->
        <div class="overflow-x-auto rounded-2xl border border-gray-100">
          <table class="w-full text-left border-collapse text-xs">
            <thead>
              <tr class="bg-gray-50 text-[11px] font-extrabold text-gray-600 uppercase tracking-wider border-b border-gray-200">
                <th class="py-3 px-4 w-28">{{ $l('File', 'Berkas') }}</th>
                <th class="py-3 px-4">{{ $l('File Name / Document Description', 'Nama Berkas / Deskripsi Dokumen') }}</th>
                <th class="py-3 px-4 w-72">{{ $l('Action / File Attachment', 'Aksi / Lampiran Berkas') }}</th>
                <th class="py-3 px-3 w-16 text-center">{{ $l('Delete', 'Hapus') }}</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
              <tr v-if="form.documents.length === 0">
                <td colspan="4" class="py-8 text-center text-gray-400 font-semibold">
                  {{ $l('No documents yet. Click "Add Document" to add one.', 'Belum ada dokumen. Klik "Tambah Dokumen" untuk menambahkan.') }}
                </td>
              </tr>
              <tr
                v-for="(doc, idx) in form.documents"
                :key="doc.id || idx"
                class="hover:bg-blue-50/20 transition"
              >
                <!-- File Label (File 1, File 2) -->
                <td class="py-3 px-4 font-mono font-bold text-gray-700">
                  <span class="px-2.5 py-1 bg-gray-100 rounded-md border border-gray-200 text-[11px]">
                    {{ doc.label || `${$l('File', 'Berkas')} ${idx + 1}` }}
                  </span>
                </td>

                <!-- File Description Name -->
                <td class="py-3 px-4">
                  <input
                    v-model="doc.name"
                    type="text"
                    required
                    :placeholder="$l('e.g. Official Training Invitation Letter', 'mis. Surat Undangan Resmi Diklat')"
                    class="w-full bg-white rounded-xl px-3 py-1.5 border border-gray-300 font-semibold text-gray-900 focus:border-[#0067AC] focus:outline-none"
                  />
                </td>

                <!-- Action Browse/Upload & Download -->
                <td class="py-3 px-4">
                  <div class="flex items-center gap-2 flex-wrap">
                    <label class="px-3 py-1.5 bg-blue-50 hover:bg-blue-100 text-[#0067AC] rounded-lg text-[11px] font-bold cursor-pointer transition shrink-0 flex items-center gap-1 border border-blue-200">
                      <Upload class="w-3 h-3" />
                      <span>{{ $l('Browse / Replace', 'Pilih / Ganti') }}</span>
                      <input
                        type="file"
                        class="hidden"
                        @change="handleDocumentFileUpload($event, doc)"
                      />
                    </label>
                    <button
                      v-if="doc.file_path"
                      type="button"
                      @click="handleAttachmentDownload(doc.file_path, doc.file_name)"
                      class="px-2.5 py-1.5 bg-emerald-50 hover:bg-emerald-100 text-emerald-700 rounded-lg text-[11px] font-bold cursor-pointer transition shrink-0 flex items-center gap-1 border border-emerald-200"
                      :title="$l('Download Document', 'Unduh Dokumen')"
                    >
                      <Download class="w-3 h-3" />
                      <span>{{ $l('Download', 'Unduh') }}</span>
                    </button>
                    <span
                      class="text-[11px] truncate max-w-[140px] text-gray-600 font-semibold"
                      :title="doc.file_name || $l('No file selected yet', 'Belum ada berkas terpilih')"
                    >
                      {{ doc.file_name || $l('No file uploaded yet', 'Belum ada berkas diunggah') }}
                    </span>
                  </div>
                </td>

                <!-- Delete Action -->
                <td class="py-3 px-3 text-center">
                  <button
                    type="button"
                    @click="removeDocumentRow(idx)"
                    class="p-1.5 text-gray-400 hover:text-rose-600 rounded-lg transition cursor-pointer"
                    :title="$l('Delete Document', 'Hapus Dokumen')"
                  >
                    <Trash2 class="w-4 h-4" />
                  </button>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>

      </div><!-- END TAB 2: MATERIALS & DOCUMENTS -->

      <!-- ========================================== -->
      <!-- TAB 4: DOCUMENTATION PHOTOS (FOTO 1-10)    -->
      <!-- ========================================== -->
      <div v-show="activeTab === 'documentation'" class="bg-white rounded-3xl p-6 border border-gray-100 shadow-2xs flex flex-col gap-4">
        <div class="flex items-center justify-between flex-wrap gap-2 pb-3 border-b border-gray-100">
          <div class="flex items-center gap-2.5">
            <div class="w-9 h-9 rounded-2xl bg-emerald-50 text-emerald-700 flex items-center justify-center font-bold">
              <Image class="w-5 h-5" />
            </div>
            <div>
              <h3 class="text-sm font-extrabold text-gray-900">{{ $l('Upload Documentation', 'Unggah Dokumentasi') }}</h3>
              <p class="text-[11px] text-gray-500">{{ $l('Upload training activity documentation photos (Photo 1 to Photo 10)', 'Unggah foto dokumentasi kegiatan pelatihan (Foto 1 s/d Foto 10)') }}</p>
            </div>
          </div>
          <span class="text-xs font-mono font-bold text-gray-500 bg-gray-100 px-3 py-1 rounded-full">
            {{ $l('Class ID:', 'Kode Kelas:') }} {{ form.class_code || 'C26_001' }}
          </span>
        </div>

        <div class="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-5 gap-3.5">
          <div
            v-for="photo in form.documentation_photos"
            :key="photo.photo_number"
            class="bg-gray-50/80 rounded-2xl border border-gray-200 p-3 flex flex-col items-center justify-between text-center gap-2 transition hover:border-blue-300 hover:bg-blue-50/20 group"
          >
            <span class="text-[11px] font-bold text-gray-700 uppercase">{{ $l('Photo', 'Foto') }} {{ photo.photo_number }}</span>
            
            <!-- Thumbnail or Placeholder -->
            <div class="w-full h-20 rounded-xl bg-white border border-dashed border-gray-300 flex items-center justify-center overflow-hidden relative">
              <img
                v-if="photo.preview_url || photo.file_path"
                :src="photo.preview_url || `/storage/${photo.file_path}`"
                :alt="$l('Documentation Photo', 'Foto Dokumentasi')"
                class="w-full h-full object-cover"
              />
              <div v-else class="flex flex-col items-center justify-center text-gray-400">
                <Image class="w-6 h-6 stroke-1 mb-1" />
                <span class="text-[9px] font-semibold">{{ $l('Empty', 'Kosong') }}</span>
              </div>
            </div>

            <!-- Upload / Download / Clear Buttons -->
            <div class="flex items-center gap-1 w-full justify-center">
              <label class="px-2 py-1 bg-white hover:bg-gray-100 border border-gray-300 rounded-lg text-[10px] font-bold text-gray-700 cursor-pointer shadow-2xs transition flex items-center gap-1">
                <Upload class="w-2.5 h-2.5" />
                <span>{{ $l('Browse', 'Pilih') }}</span>
                <input
                  type="file"
                  accept="image/*"
                  class="hidden"
                  @change="handlePhotoUpload($event, photo)"
                />
              </label>
              <button
                v-if="photo.file_path"
                type="button"
                @click="handleAttachmentDownload(photo.file_path, photo.file_name)"
                class="p-1 text-emerald-700 hover:bg-emerald-100 rounded-lg cursor-pointer"
                :title="$l('Download Photo', 'Unduh Foto')"
              >
                <Download class="w-3 h-3" />
              </button>
              <button
                v-if="photo.file_name || photo.preview_url"
                type="button"
                @click="clearPhoto(photo)"
                class="p-1 text-gray-400 hover:text-rose-600 rounded-lg cursor-pointer"
                :title="$l('Delete Photo', 'Hapus Foto')"
              >
                <Trash2 class="w-3 h-3" />
              </button>
            </div>
            
            <span v-if="photo.file_name" class="text-[9px] text-gray-500 truncate max-w-[100px]" :title="photo.file_name">
              {{ photo.file_name }}
            </span>
          </div>
        </div>
      </div>

      <!-- ========================================== -->
      <!-- TAB 3: EVALUATION (SS2 9 QUESTIONNAIRE)    -->
      <!-- ========================================== -->
      <div v-show="activeTab === 'evaluation'" class="bg-white rounded-3xl p-6 border border-gray-100 shadow-2xs flex flex-col gap-4">
        <div class="flex items-center justify-between flex-wrap gap-3 pb-3 border-b border-gray-100">
          <div class="flex items-center gap-2.5">
            <div class="w-9 h-9 rounded-2xl bg-rose-50 text-rose-700 flex items-center justify-center font-bold">
              <Award class="w-5 h-5" />
            </div>
            <div>
              <h3 class="text-sm font-extrabold text-gray-900">{{ $l('Evaluation', 'Evaluasi') }}</h3>
              <p class="text-[11px] text-gray-500">{{ $l('Satisfaction scale 1 to 4', 'Skala kepuasan 1 s/d 4') }}</p>
            </div>
          </div>

          <div class="flex items-center gap-3 flex-wrap">
            <button
              type="button"
              @click="addEvaluationItem"
              class="inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-full bg-[#0067AC] hover:bg-[#00558F] text-white text-xs font-bold shadow-xs transition cursor-pointer"
            >
              <Plus class="w-3.5 h-3.5" />
              <span>{{ $l('Add Evaluation', 'Tambah Evaluasi') }}</span>
            </button>
          </div>
        </div>

        <div class="space-y-2.5 text-xs">
          <div
            v-if="form.evaluation_config.length === 0"
            class="py-6 text-center text-gray-400 font-semibold border border-dashed border-gray-200 rounded-2xl"
          >
            {{ $l('No evaluation questions selected. Click "Add Evaluation" above to add one.', 'Belum ada pertanyaan evaluasi. Klik "Tambah Evaluasi" di atas untuk menambahkan.') }}
          </div>
          <div
            v-for="(item, idx) in form.evaluation_config"
            :key="item.id || idx"
            class="flex flex-col sm:flex-row items-stretch sm:items-center justify-between gap-2.5 bg-[#f8fafc] p-3 rounded-2xl border border-gray-100"
          >
            <template v-if="item.is_custom">
              <div class="w-full sm:w-44 shrink-0">
                <AppSearchableSelect
                  v-model="item.category"
                  :options="evalCategoryOptions"
                  :placeholder="$l('Category...', 'Kategori...')"
                  :search-placeholder="$l('Search category...', 'Cari kategori...')"
                  input-class="bg-white border-gray-200 rounded-xl px-2.5 py-1.5 font-bold text-gray-800"
                  @change="item.master_question_id = ''; item.question = ''"
                />
              </div>

              <div class="flex-1">
                <AppSearchableSelect
                  :model-value="item.master_question_id || ''"
                  :options="getEvalQuestionSelectOptions(item.category)"
                  :placeholder="$l('-- Select Evaluation Question --', '-- Pilih Pertanyaan Evaluasi --')"
                  :search-placeholder="$l('Search evaluation question...', 'Cari pertanyaan evaluasi...')"
                  input-class="bg-white border-gray-200 rounded-xl px-3 py-1.5 font-semibold text-gray-800"
                  @change="(val) => onEvalQuestionSelected(item, val)"
                />
              </div>
            </template>

            <div v-else class="flex items-center gap-2.5 flex-1">
              <span
                class="px-2.5 py-0.5 rounded-md font-bold text-[10px] uppercase border shrink-0"
                :class="item.category === 'Materi' ? 'bg-blue-50 text-[#0067AC] border-blue-200' : item.category === 'Pengajar' ? 'bg-amber-50 text-amber-700 border-amber-200' : 'bg-purple-50 text-purple-700 border-purple-200'"
              >
                {{ getEvalCategoryLabel(item.category) }}
              </span>
              <span class="font-bold text-gray-800">{{ getEvalQuestionDisplay(item) }}</span>
            </div>

            <button
              type="button"
              @click="removeEvaluationItem(idx)"
              class="p-2 rounded-xl text-gray-400 hover:text-rose-600 hover:bg-rose-50 transition cursor-pointer self-end sm:self-center shrink-0"
              :title="$l('Remove from list', 'Hapus dari daftar')"
            >
              <Trash2 class="w-4 h-4" />
            </button>
          </div>
        </div>
      </div>

      <!-- ========================================== -->
      <!-- TAB 5: PESERTA DIKLAT (ROSTER)             -->
      <!-- ========================================== -->
      <div v-show="activeTab === 'roster'" class="bg-white rounded-3xl p-6 border border-gray-100 shadow-2xs flex flex-col gap-4">
        <div class="flex items-center justify-between flex-wrap gap-2 pb-3 border-b border-gray-100">
          <div class="flex items-center gap-2.5">
            <div class="w-9 h-9 rounded-2xl bg-teal-50 text-teal-700 flex items-center justify-center font-bold">
              <Users class="w-5 h-5" />
            </div>
            <div>
              <h3 class="text-sm font-extrabold text-gray-900">{{ $l('Enrolled Participants in This Class Batch', 'Peserta Terdaftar di Angkatan Kelas Ini') }}</h3>
              <p class="text-[11px] text-gray-500">
                {{ isOpenForAllClass
                  ? $l('Total enrolled:', 'Total terdaftar:')
                  : $l('Total enrolled:', 'Total terdaftar:')
                }}
                <strong>{{ form.enrolled_participants.length }}</strong>
                <template v-if="isOpenForAllClass">
                  ({{ $l('Open for All — Unlimited Quota', 'Open for All — Kuota Tanpa Batas') }})
                </template>
                <template v-else>
                  {{ $l('of quota', 'dari kuota') }} <strong>{{ form.max_quota }}</strong> {{ $l('participants', 'peserta') }}
                </template>
              </p>
            </div>
          </div>

          <div class="flex items-center gap-2 flex-wrap">
            <button
              type="button"
              @click="openParticipantImportModal"
              class="px-3.5 py-2 bg-white hover:bg-blue-50 border border-[#0067AC]/30 text-[#0067AC] rounded-xl text-xs font-bold transition flex items-center gap-1.5 shadow-2xs cursor-pointer"
            >
              <FileSpreadsheet class="w-3.5 h-3.5" />
              <span>{{ $l('Import CSV / Excel', 'Impor CSV / Excel') }}</span>
            </button>
            <button
              v-if="availableNominations.length > 0"
              type="button"
              @click="selectAllNominations"
              class="px-3 py-2 bg-blue-50 text-[#0067AC] rounded-xl text-xs font-bold hover:bg-blue-100 transition cursor-pointer"
            >
              {{ $l('Select All Nominations', 'Pilih Semua Nominasi') }} ({{ availableNominations.length }})
            </button>
            <button
              v-if="form.enrolled_participants.length > 0"
              type="button"
              @click="clearAllParticipants"
              class="px-3 py-2 bg-gray-100 text-gray-600 rounded-xl text-xs font-bold hover:bg-gray-200 transition cursor-pointer"
            >
              {{ $l('Clear All', 'Kosongkan') }}
            </button>
          </div>
        </div>

        <!-- Quick Select from Master Pegawai Strip -->
        <div class="bg-blue-50/50 p-3 rounded-2xl border border-blue-100 flex flex-col sm:flex-row items-center gap-2.5 text-xs">
          <span class="text-gray-700 font-bold shrink-0 flex items-center gap-1.5">
            <UserCheck class="w-4 h-4 text-[#0067AC]" />
            <span>{{ $l('Quick Select Employee:', 'Pilih Cepat Pegawai:') }}</span>
          </span>
          <div class="flex-1 w-full">
            <AppSearchableSelect
              v-model="selectedQuickKaryawanId"
              :options="quickKaryawanOptions"
              :placeholder="$l('-- Select Employee --', '-- Pilih Pegawai --')"
              :search-placeholder="$l('Search NIK, name, department, or position...', 'Cari NIK, nama, departemen, atau jabatan...')"
              input-class="bg-white border-gray-300 font-medium text-gray-800"
              @change="onQuickKaryawanSelected"
            />
          </div>
          <button
            type="button"
            @click="addQuickKaryawan"
            :disabled="!selectedQuickKaryawanId"
            class="bg-[#0067AC] hover:bg-[#00528c] text-white font-bold rounded-xl py-2 px-4 shadow-xs transition flex items-center justify-center gap-1 cursor-pointer shrink-0 disabled:opacity-40"
          >
            <Plus class="w-4 h-4" />
            <span>{{ $l('Add', 'Tambahkan') }}</span>
          </button>
        </div>

        <!-- Participant List Table -->
        <div class="overflow-x-auto rounded-2xl border border-gray-100">
          <table class="w-full text-left border-collapse text-xs">
            <thead>
              <tr class="bg-gray-50 text-[11px] font-extrabold text-gray-600 uppercase tracking-wider border-b border-gray-200">
                <th class="py-3 px-3 w-12 text-center">No</th>
                <th class="py-3 px-4 w-32">NIK</th>
                <th class="py-3 px-4">{{ $l('Participant Name', 'Nama Peserta') }}</th>
                <th class="py-3 px-4">{{ $l('Division / Work Unit', 'Divisi / Unit Kerja') }}</th>
                <th class="py-3 px-4 w-40">{{ $l('Position', 'Jabatan') }}</th>
                <th class="py-3 px-3 w-16 text-center">{{ $l('Action', 'Aksi') }}</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
              <tr v-if="form.enrolled_participants.length === 0">
                <td colspan="6" class="py-8 text-center text-gray-400 font-semibold">
                  {{ $l('No participants enrolled yet. Add manually or click "Select All Nominations".', 'Belum ada peserta terdaftar. Tambahkan manual atau klik "Pilih Semua Nominasi".') }}
                </td>
              </tr>
              <tr
                v-for="(p, idx) in form.enrolled_participants"
                :key="idx"
                class="hover:bg-blue-50/20 transition"
              >
                <td class="py-2.5 px-3 text-center font-bold text-gray-500">{{ idx + 1 }}</td>
                <td class="py-2.5 px-4 font-mono font-bold text-gray-700">{{ p.nik || '-' }}</td>
                <td class="py-2.5 px-4 font-extrabold text-gray-900">{{ p.name }}</td>
                <td class="py-2.5 px-4 font-medium text-gray-700">{{ p.department || '-' }}</td>
                <td class="py-2.5 px-4 text-gray-600">{{ p.position || 'Staff' }}</td>
                <td class="py-2.5 px-3 text-center">
                  <button
                    type="button"
                    @click="removeParticipant(idx)"
                    class="p-1.5 text-gray-400 hover:text-rose-600 rounded-lg transition cursor-pointer"
                    :title="$l('Remove Participant', 'Hapus Peserta')"
                  >
                    <Trash2 class="w-4 h-4" />
                  </button>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>

      <!-- ========================================== -->
      <!-- BOTTOM ACTIONS: SUBMIT & CANCEL            -->
      <!-- ========================================== -->
      <div v-if="activeTab !== 'attendance'" class="flex items-center justify-end gap-3 pt-4 border-t border-gray-200">
        <button
          type="button"
          @click="emit('back')"
          class="px-6 py-3 rounded-2xl text-xs font-bold text-gray-700 bg-white border border-gray-300 hover:bg-gray-100 transition cursor-pointer"
        >
          {{ $t('common.cancel') }}
        </button>
        <button
          type="submit"
          :disabled="isSubmitting"
          class="px-8 py-3 rounded-2xl text-xs font-bold bg-[#0067AC] hover:bg-[#00558F] text-white shadow-md transition flex items-center gap-2 cursor-pointer disabled:opacity-50"
        >
          <Save class="w-4 h-4" />
          <span>{{ isSubmitting ? $l('Saving...', 'Menyimpan...') : (isEditMode ? $l('Save Class Changes', 'Simpan Perubahan Kelas') : $l('Open New Class Batch', 'Buka Angkatan Kelas Baru')) }}</span>
        </button>
      </div>

    </form>

    <!-- ========================================== -->
    <!-- TAB 6: ATTENDANCE (ABSENSI + EXCEL + MOVE) -->
    <!-- ========================================== -->
    <div v-if="isEditMode && activeTab === 'attendance'">
      <ClassAttendanceTab
        :class-id="props.editClassId"
        :training-class="loadedClassDetail"
        :other-batch-enrollments="otherBatchEnrollments"
        :class-stats="loadedClassStats"
        @refresh-class="reloadLoadedClassDetail"
      />
    </div>
    </template>

    <!-- Modal Pilih dari Master Pegawai -->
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
              <h3 class="font-extrabold text-base text-gray-900">{{ $l('Select Participants', 'Pilih Peserta') }}</h3>
              <p class="text-xs text-gray-500">
                {{ $l('Select active Bank Woori Saudara employees to enroll in this class batch', 'Pilih pegawai aktif Bank Woori Saudara untuk didaftarkan ke angkatan kelas ini') }}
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
        <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 pt-4 pb-2 text-xs">
          <div class="sm:col-span-2 relative">
            <input
              v-model="searchPegawai"
              type="text"
              :placeholder="$l('Search NIK, Employee Name, Position, or Branch...', 'Cari NIK, Nama Pegawai, Jabatan, atau Cabang...')"
              class="w-full pl-9 pr-3 py-2 bg-gray-50 border border-gray-200 rounded-xl text-xs text-gray-800 placeholder-gray-400 focus:outline-none focus:border-[#0067AC]"
            />
            <Search class="w-4 h-4 text-gray-400 absolute left-3 top-2.5" />
          </div>

          <div class="w-full">
            <AppSearchableSelect
              v-model="filterPegawaiDept"
              :options="deptFilterOptions"
              :placeholder="$l('-- All Work Units --', '-- Seluruh Unit Kerja --')"
              :search-placeholder="$l('Search work unit...', 'Cari unit kerja...')"
              input-class="bg-gray-50 border-gray-200 text-gray-700 py-2"
            />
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
                    :checked="filteredMasterPegawai.length > 0 && filteredMasterPegawai.filter(k => !isPegawaiEnrolled(k)).every(k => selectedPegawaiIds.includes(k.karyawan_id))"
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
                  {{ $l('No employees match the search criteria.', 'Tidak ada data pegawai yang sesuai dengan pencarian.') }}
                </td>
              </tr>
              <tr
                v-for="k in filteredMasterPegawai"
                :key="k.karyawan_id"
                @click="toggleSelectPegawai(k)"
                class="hover:bg-blue-50/30 transition cursor-pointer"
                :class="isPegawaiEnrolled(k) ? 'bg-gray-50/70 opacity-60 cursor-not-allowed' : selectedPegawaiIds.includes(k.karyawan_id) ? 'bg-blue-50/50' : ''"
              >
                <td class="py-2.5 px-3 text-center" @click.stop>
                  <input
                    v-if="!isPegawaiEnrolled(k)"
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
                    v-if="isPegawaiEnrolled(k)"
                    class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-gray-100 text-gray-600 border border-gray-200"
                  >
                    {{ getOtherBatchForPegawai(k) ? `${$l('In:', 'Di:')} ${getOtherBatchForPegawai(k)}` : $l('Enrolled', 'Terdaftar') }}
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
              class="px-4 py-2 rounded-xl text-xs font-semibold text-gray-600 hover:bg-gray-100 transition cursor-pointer"
            >
              {{ $t('common.cancel') }}
            </button>
            <button
              type="button"
              @click="addSelectedPegawaiToClass"
              :disabled="selectedPegawaiIds.length === 0"
              class="px-5 py-2 rounded-xl bg-[#0067AC] hover:bg-[#00528c] text-white text-xs font-bold transition cursor-pointer disabled:opacity-40"
            >
              {{ $l('Add to Class', 'Tambahkan ke Kelas') }} ({{ selectedPegawaiIds.length }})
            </button>
          </div>
        </div>

      </div>
    </div>

    <!-- ========================================== -->
    <!-- MODAL: IMPORT PARTICIPANTS (CSV / EXCEL)   -->
    <!-- ========================================== -->
    <div
      v-if="showParticipantImportModal"
      class="fixed inset-0 z-50 overflow-y-auto flex items-center justify-center p-4"
      @click.self="showParticipantImportModal = false"
    >
      <div class="fixed inset-0 bg-slate-950/70 backdrop-blur-xs transition-opacity" @click="showParticipantImportModal = false"></div>

      <div class="relative bg-white rounded-3xl max-w-3xl w-full p-6 shadow-2xl border border-gray-100 flex flex-col gap-4 z-10 max-h-[90vh]">
        <!-- Header -->
        <div class="flex items-center justify-between pb-3 border-b border-gray-100 shrink-0">
          <div class="flex items-center gap-3">
            <div class="w-9 h-9 rounded-xl bg-blue-50 text-[#0067AC] flex items-center justify-center font-bold">
              <FileSpreadsheet class="w-5 h-5" />
            </div>
            <div>
              <h3 class="font-extrabold text-sm text-[#002855]">
                {{ $l('Import Class Participants (CSV / Excel)', 'Impor Peserta Angkatan Kelas (CSV / Excel)') }}
              </h3>
              <p class="text-[11px] text-gray-500">
                {{ $l('Download the template (.xlsx or .csv) first, fill participant rows, then upload to preview before adding.', 'Unduh templat (.xlsx atau .csv) terlebih dahulu, lengkapi daftar peserta, lalu unggah untuk pratinjau sebelum ditambahkan.') }}
              </p>
            </div>
          </div>
          <button
            type="button"
            @click="showParticipantImportModal = false"
            class="w-8 h-8 rounded-full bg-gray-100 hover:bg-gray-200 text-gray-500 flex items-center justify-center cursor-pointer"
          >
            <X class="w-4 h-4" />
          </button>
        </div>

        <!-- Step 1: Download Template (.xlsx / .csv) -->
        <div class="flex flex-wrap items-center justify-between gap-3 bg-[#f8fafc] p-4 rounded-2xl border border-gray-200 text-xs shrink-0">
          <div>
            <p class="font-bold text-gray-800">{{ $l('Step 1: Download Participant Template', 'Langkah 1: Unduh Templat Daftar Peserta') }}</p>
            <p class="text-[11px] text-gray-500 mt-0.5">{{ $l('Columns: NIK, Nama, Divisi / Unit Kerja, Jabatan, Kantor Cabang.', 'Kolom: NIK, Nama, Divisi / Unit Kerja, Jabatan, Kantor Cabang.') }}</p>
          </div>
          <div class="flex items-center gap-2 flex-wrap">
            <button
              type="button"
              @click="downloadParticipantXlsxTemplate"
              class="px-3.5 py-2 rounded-xl bg-white hover:bg-blue-50 border border-[#0067AC]/30 text-[#0067AC] font-bold flex items-center gap-1.5 transition cursor-pointer"
            >
              <Download class="w-3.5 h-3.5" />
              <span>{{ $l('Download .xlsx', 'Unduh .xlsx') }}</span>
            </button>
            <button
              type="button"
              @click="downloadParticipantCsvTemplate"
              class="px-3.5 py-2 rounded-xl bg-white hover:bg-emerald-50 border border-emerald-200 text-emerald-700 font-bold flex items-center gap-1.5 transition cursor-pointer"
            >
              <Download class="w-3.5 h-3.5" />
              <span>{{ $l('Download .csv', 'Unduh .csv') }}</span>
            </button>
          </div>
        </div>

        <!-- Step 2: Upload CSV / Excel -->
        <div
          @dragover.prevent
          @drop.prevent="handleParticipantFileDrop"
          @click="participantImportInputRef?.click()"
          class="border-2 border-dashed border-gray-300 hover:border-[#0067AC] rounded-2xl p-5 text-center transition cursor-pointer shrink-0"
        >
          <input
            ref="participantImportInputRef"
            type="file"
            accept=".xlsx,.xls,.csv"
            class="hidden"
            @change="handleParticipantFileChange"
          />
          <div class="flex flex-col items-center gap-2">
            <Upload class="w-7 h-7 text-[#0067AC]" />
            <span class="text-xs font-bold text-gray-800">
              {{ participantImportFileName ? participantImportFileName : $l('Step 2: Select or drop a .csv / .xlsx / .xls file', 'Langkah 2: Pilih atau seret berkas .csv / .xlsx / .xls') }}
            </span>
            <span class="text-[11px] text-gray-400">
              {{ $l('Matches employee NIK automatically against BWS Employee Master.', 'Mencocokkan NIK pegawai secara otomatis terhadap Master Data Karyawan BWS.') }}
            </span>
          </div>
        </div>

        <!-- Parse Error -->
        <div v-if="participantImportError" class="p-3 rounded-xl bg-rose-50 border border-rose-200 text-rose-700 text-xs flex items-center gap-2 shrink-0">
          <AlertCircle class="w-4 h-4 shrink-0" />
          <span>{{ participantImportError }}</span>
        </div>

        <!-- Preview Table & Mode -->
        <div v-if="participantImportParsed.length > 0" class="flex-1 overflow-auto space-y-3">
          <div class="flex flex-wrap items-center justify-between gap-2 text-xs">
            <span class="px-2.5 py-1 rounded-full bg-blue-50 text-[#0067AC] font-bold">
              {{ $l('Parsed Rows:', 'Baris Terbaca:') }} {{ participantImportParsed.length }}
            </span>

            <div class="flex items-center gap-3">
              <label class="flex items-center gap-1.5 cursor-pointer font-semibold text-gray-700">
                <input type="radio" v-model="participantImportMode" value="append" class="text-[#0067AC]" />
                <span>{{ $l('Append to List', 'Tambahkan ke Daftar') }}</span>
              </label>
              <label class="flex items-center gap-1.5 cursor-pointer font-semibold text-gray-700">
                <input type="radio" v-model="participantImportMode" value="replace" class="text-[#0067AC]" />
                <span>{{ $l('Replace Current List', 'Ganti Daftar Saat Ini') }}</span>
              </label>
            </div>
          </div>

          <div class="overflow-x-auto border border-gray-200 rounded-2xl">
            <table class="w-full text-left text-[11px]">
              <thead class="bg-gray-50 text-gray-600 font-bold border-b border-gray-200">
                <tr>
                  <th class="py-2 px-3">NIK</th>
                  <th class="py-2 px-3">{{ $l('Full Name', 'Nama Lengkap') }}</th>
                  <th class="py-2 px-3">{{ $l('Division / Work Unit', 'Divisi / Unit Kerja') }}</th>
                  <th class="py-2 px-3">{{ $l('Position', 'Jabatan') }}</th>
                  <th class="py-2 px-3 text-center">{{ $l('Master Match', 'Cocok Master') }}</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-gray-100">
                <tr v-for="(row, idx) in participantImportParsed" :key="idx">
                  <td class="py-1.5 px-3 font-mono font-bold text-[#0067AC]">{{ row.nik }}</td>
                  <td class="py-1.5 px-3 font-bold text-gray-900">{{ row.name }}</td>
                  <td class="py-1.5 px-3 text-gray-600">{{ row.department }}</td>
                  <td class="py-1.5 px-3 text-gray-600">{{ row.position }}</td>
                  <td class="py-1.5 px-3 text-center">
                    <span
                      class="px-2 py-0.5 rounded-full text-[10px] font-bold"
                      :class="row.matched_master ? 'bg-emerald-50 text-emerald-700' : 'bg-amber-50 text-amber-700'"
                    >
                      {{ row.matched_master ? $l('Matched', 'Terdaftar') : $l('Manual / External', 'Manual / Eksternal') }}
                    </span>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>

        <!-- Footer -->
        <div class="flex items-center justify-end gap-2 pt-3 border-t border-gray-100 shrink-0">
          <button
            type="button"
            @click="showParticipantImportModal = false"
            class="px-4 py-2 rounded-full border border-gray-200 text-xs font-bold text-gray-600 hover:bg-gray-50 cursor-pointer"
          >
            {{ $t('common.cancel') }}
          </button>
          <button
            type="button"
            :disabled="participantImportParsed.length === 0"
            @click="confirmParticipantImport"
            class="px-5 py-2 rounded-full bg-[#0067AC] hover:bg-[#00528c] text-white text-xs font-bold transition cursor-pointer disabled:opacity-40 flex items-center gap-1.5"
          >
            <Check class="w-3.5 h-3.5" />
            <span>{{ $l('Apply to Participant List', 'Terapkan ke Daftar Peserta') }} ({{ participantImportParsed.length }})</span>
          </button>
        </div>
      </div>
    </div>

    <!-- Quick Add New Master Material Modal -->
    <div v-if="showNewMaterialModal" class="fixed inset-0 z-50 bg-black/40 backdrop-blur-xs flex items-center justify-center p-4">
      <div class="bg-white rounded-3xl shadow-xl border border-gray-100 w-full max-w-lg overflow-hidden">
        <div class="px-6 py-4 border-b border-gray-100 flex items-center justify-between">
          <div>
            <h3 class="text-sm font-extrabold text-[#002855]">{{ $l('Add New Material', 'Tambah Materi Baru') }}</h3>
            <p class="text-[11px] text-gray-500">{{ $l('Saved directly to Material Master and selected for this class.', 'Langsung tersimpan ke Master Materi dan terpilih di kelas ini.') }}</p>
          </div>
          <button type="button" @click="showNewMaterialModal = false" class="p-1 text-gray-400 hover:text-gray-600 cursor-pointer">
            <X class="w-4 h-4" />
          </button>
        </div>

        <form @submit.prevent="saveQuickMaterial" class="p-6 space-y-4 text-xs">
          <div>
            <label class="block font-bold text-gray-700 mb-1">
              {{ $l('Material Code', 'Kode Materi') }}
              <span class="text-gray-400 font-normal">({{ $l('leave blank for auto-code', 'kosongkan untuk otomatis') }})</span>
            </label>
            <input
              v-model="newMaterialForm.code"
              type="text"
              :placeholder="$l('e.g. MAT-005', 'mis. MAT-005')"
              class="w-full px-3.5 py-2 rounded-xl border border-gray-300 font-mono font-bold text-gray-900 focus:border-[#0067AC] focus:outline-none"
            />
          </div>

          <div>
            <label class="block font-bold text-gray-700 mb-1">
              {{ $l('Material Title', 'Nama Materi') }} <span class="text-rose-500">*</span>
            </label>
            <input
              v-model="newMaterialForm.name"
              type="text"
              required
              :placeholder="$l('e.g. Credit Risk Management', 'mis. Manajemen Risiko Kredit')"
              class="w-full px-3.5 py-2 rounded-xl border border-gray-300 font-semibold text-gray-900 focus:border-[#0067AC] focus:outline-none"
            />
          </div>

          <div>
            <div class="flex items-center justify-between mb-1">
              <label class="font-bold text-gray-700">
                {{ $l('Facilitators (Select one or more)', 'Fasilitator (Bisa pilih lebih dari satu)') }}
              </label>
              <span class="text-[11px] font-bold text-[#0067AC]">
                {{ newMaterialForm.facilitator_ids.length }} {{ $l('selected', 'dipilih') }}
              </span>
            </div>
            <input
              v-model="newMaterialFacSearch"
              type="text"
              :placeholder="$l('Filter facilitators...', 'Cari nama fasilitator...')"
              class="w-full px-3 py-1.5 mb-2 rounded-xl border border-gray-200 bg-[#f8fafc] text-xs focus:border-[#0067AC] focus:outline-none"
            />
            <div class="max-h-40 overflow-y-auto border border-gray-200 rounded-xl divide-y divide-gray-100 bg-[#f8fafc]/50">
              <label
                v-for="fac in filteredFacilitatorsForNewMaterial"
                :key="fac.id"
                class="flex items-center gap-2.5 px-3 py-2 hover:bg-blue-50/40 cursor-pointer"
              >
                <input
                  type="checkbox"
                  :checked="newMaterialForm.facilitator_ids.includes(fac.id)"
                  @change="toggleNewMaterialFacilitator(fac.id)"
                  class="w-4 h-4 rounded text-[#0067AC] focus:ring-[#0067AC]"
                />
                <div class="flex-1 min-w-0">
                  <p class="font-bold text-gray-800 truncate">{{ fac.name }}</p>
                  <p class="text-[10px] text-gray-400">{{ fac.code }} &bull; {{ fac.type }}</p>
                </div>
              </label>
            </div>
          </div>

          <div class="flex justify-end gap-2 pt-3 border-t border-gray-100">
            <button
              type="button"
              @click="showNewMaterialModal = false"
              class="px-4 py-2 rounded-xl border border-gray-200 text-gray-600 font-bold hover:bg-gray-50 cursor-pointer"
            >
              {{ $l('Cancel', 'Batal') }}
            </button>
            <button
              type="submit"
              :disabled="isCreatingMaterial"
              class="px-5 py-2 rounded-xl bg-[#0067AC] hover:bg-[#00558F] text-white font-bold flex items-center gap-1.5 cursor-pointer disabled:opacity-50"
            >
              <Save class="w-3.5 h-3.5" />
              <span>{{ isCreatingMaterial ? $l('Saving...', 'Menyimpan...') : $l('Save & Select', 'Simpan & Pilih') }}</span>
            </button>
          </div>
        </form>
      </div>
    </div>

  </div>
</template>
