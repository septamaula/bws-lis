<script setup>
import { ref, computed, onMounted, watch, defineAsyncComponent } from 'vue'
import {
  History,
  Compass,
  Layers,
  GraduationCap,
  Users,
  Wallet,
  ArrowRightLeft,
  Award,
  FileSpreadsheet,
  FileText,
  Printer,
  Download,
  RefreshCw,
  ChevronDown,
  ChevronRight,
  CheckCircle2,
  Clock,
  Building2,
  UserCheck,
  MapPin,
  Eye,
  X,
  Filter
} from 'lucide-vue-next'
import apiClient from '@/api/client'
import { useI18n } from '@/i18n'
import AppSearchableSelect from '@/components/AppSearchableSelect.vue'
const DataTable = defineAsyncComponent(() => import('@/components/DataTable.vue'))

const { l, locale } = useI18n()

const props = defineProps({
  initialProposalId: {
    type: [Number, String],
    default: null
  }
})

const emit = defineEmits(['open-tna-detail', 'open-program-detail', 'open-class-detail', 'select-tna'])

const optionsLoading = ref(false)
const historyLoading = ref(false)
const sectionLoading = ref('')
const exportingExcel = ref(false)
const exportingFullData = ref(false)
const errorMessage = ref('')

const tnaOptionsRaw = ref([])
const selectedTnaId = ref(props.initialProposalId ? Number(props.initialProposalId) : '')

const historyData = ref(null)
const loadedSections = ref(new Set())
const loadedProgramNodes = ref(new Set())
const loadingProgramNodes = ref(new Set())
const activeSubTab = ref('lineage')
const stageFilter = ref('ALL')
const expandedProgramIds = ref(new Set())

const tnaSelectOptions = computed(() =>
  tnaOptionsRaw.value.map(p => {
    const statusLabel = p.status === 'APPROVED'
      ? l('Approved', 'Disetujui')
      : p.status === 'REJECTED'
        ? l('Rejected', 'Ditolak')
        : p.status === 'DRAFT'
          ? l('Draft', 'Draf')
          : l('In Review', 'Dalam Peninjauan')
    const cycleLabel = p.tna_status === 'Aktif' ? l('Active Cycle', 'Siklus Aktif') : l('Closed Cycle', 'Siklus Ditutup')
    return {
      value: p.id,
      label: `${l('Fiscal Year', 'Tahun')} ${p.year} — ${p.proposal_code} (${statusLabel} • ${cycleLabel})`,
      subLabel: `${p.department || 'Bank Wide'} • ${l('Budget', 'Anggaran')}: ${formatRupiah(p.total_budget_requested)}`
    }
  })
)

function formatRupiah(num) {
  const n = Number(num || 0)
  return new Intl.NumberFormat('id-ID', {
    style: 'currency',
    currency: 'IDR',
    maximumFractionDigits: 0
  }).format(n)
}

function formatDate(val) {
  if (!val) return '-'
  const d = new Date(val)
  if (Number.isNaN(d.getTime())) return String(val)
  return new Intl.DateTimeFormat(locale.value === 'en' ? 'en-US' : 'id-ID', {
    day: '2-digit',
    month: 'short',
    year: 'numeric'
  }).format(d)
}

function formatDateTime(val) {
  if (!val) return '-'
  const d = new Date(val)
  if (Number.isNaN(d.getTime())) return String(val)
  return new Intl.DateTimeFormat(locale.value === 'en' ? 'en-US' : 'id-ID', {
    day: '2-digit',
    month: 'short',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit'
  }).format(d)
}

function statusBadgeClass(status) {
  const s = String(status || '').toUpperCase()
  if (['APPROVED', 'DISBURSED', 'PASSED', 'AKTIF'].includes(s)) {
    return 'bg-emerald-50 text-emerald-700 border-emerald-200'
  }
  if (['REJECTED', 'FAILED', 'CLOSED'].includes(s)) {
    return 'bg-rose-50 text-rose-700 border-rose-200'
  }
  return 'bg-amber-50 text-amber-700 border-amber-200'
}

function formatStatusLabel(status) {
  const s = String(status || '').toUpperCase()
  const map = {
    APPROVED: l('Approved', 'Disetujui'),
    SUBMITTED: l('Submitted', 'Diajukan'),
    DRAFT: l('Draft', 'Draf'),
    REVISED: l('Needs Revision', 'Perlu Revisi'),
    REJECTED: l('Rejected', 'Ditolak'),
    PENDING_CHECKER: l('Pending Checker', 'Menunggu Pemeriksa'),
    PENDING_APPROVAL: l('Pending Approval', 'Menunggu Persetujuan'),
    DISBURSED: l('Disbursed', 'Dicairkan'),
    PASSED: l('Passed', 'Lulus'),
    FAILED: l('Failed', 'Tidak Lulus'),
    IN_PROGRESS: l('In Progress', 'Sedang Berjalan'),
    ENROLLED: l('Enrolled', 'Terdaftar')
  }
  return map[s] || (status || '-')
}

function stageBadgeMeta(stage) {
  switch (stage) {
    case 'TNA':
    case 'TNA_APPROVAL':
      return {
        label: l('TNA', 'TNA'),
        cls: 'bg-sky-50 text-[#0067AC] border-sky-200'
      }
    case 'BUDGET_TRANSFER':
      return {
        label: l('Budget Reallocation', 'Transfer Anggaran'),
        cls: 'bg-purple-50 text-purple-700 border-purple-200'
      }
    case 'PROGRAM':
    case 'PROGRAM_APPROVAL':
      return {
        label: l('Work Program', 'Program Pelatihan'),
        cls: 'bg-indigo-50 text-indigo-700 border-indigo-200'
      }
    case 'CLASS':
      return {
        label: l('Class Batch', 'Pelaksanaan Kelas'),
        cls: 'bg-emerald-50 text-emerald-700 border-emerald-200'
      }
    case 'FINANCE':
      return {
        label: l('Finance', 'Keuangan'),
        cls: 'bg-amber-50 text-amber-800 border-amber-200'
      }
    default:
      return {
        label: stage || '-',
        cls: 'bg-gray-100 text-gray-700 border-gray-200'
      }
  }
}

async function fetchTnaOptions() {
  optionsLoading.value = true
  try {
    const { data } = await apiClient.get('/tna/history-options')
    tnaOptionsRaw.value = data.proposals || []
  } catch (err) {
    errorMessage.value = err.response?.data?.message || l('Failed to load TNA options.', 'Gagal memuat daftar pilihan TNA.')
  } finally {
    optionsLoading.value = false
  }
}

function mergeById(existingList, incomingList) {
  const map = new Map()
  ;(existingList || []).forEach(item => map.set(item.id, item))
  ;(incomingList || []).forEach(item => map.set(item.id, item))
  return Array.from(map.values())
}

async function loadTnaHistory(idToLoad = selectedTnaId.value) {
  const numId = Number(idToLoad)
  if (!numId) {
    historyData.value = null
    return
  }
  historyLoading.value = true
  errorMessage.value = ''
  loadedSections.value = new Set(['overview', 'programs'])
  loadedProgramNodes.value = new Set()
  loadingProgramNodes.value = new Set()
  expandedProgramIds.value = new Set()
  activeSubTab.value = 'lineage'

  try {
    const { data } = await apiClient.get(`/tna/${numId}/history`, {
      params: { section: 'overview' }
    })
    historyData.value = {
      proposal: data.proposal,
      summary: data.summary || {},
      programs: data.programs || [],
      classes: [],
      enrollments: [],
      budget_transfers: [],
      transactions: [],
      milestones: []
    }
    emit('select-tna', numId)
  } catch (err) {
    historyData.value = null
    errorMessage.value = err.response?.data?.message || l('Failed to fetch TNA history data.', 'Gagal memuat data riwayat TNA.')
  } finally {
    historyLoading.value = false
  }
}

async function ensureSectionLoaded(sectionName) {
  const numId = Number(selectedTnaId.value)
  if (!numId || !historyData.value) return
  if (loadedSections.value.has(sectionName) || loadedSections.value.has('all')) return

  sectionLoading.value = sectionName
  try {
    const { data } = await apiClient.get(`/tna/${numId}/history`, {
      params: { section: sectionName }
    })
    if (data.classes) {
      historyData.value.classes = data.classes
    }
    if (data.enrollments) {
      historyData.value.enrollments = data.enrollments
    }
    if (data.budget_transfers) {
      historyData.value.budget_transfers = data.budget_transfers
    }
    if (data.transactions) {
      historyData.value.transactions = data.transactions
    }
    if (data.milestones) {
      historyData.value.milestones = data.milestones
    }
    const nextSections = new Set(loadedSections.value)
    nextSections.add(sectionName)
    loadedSections.value = nextSections
  } catch (err) {
    errorMessage.value = err.response?.data?.message || l('Failed to load section data.', 'Gagal memuat data bagian ini.')
  } finally {
    if (sectionLoading.value === sectionName) {
      sectionLoading.value = ''
    }
  }
}

async function ensureProgramNodeLoaded(progId) {
  const numId = Number(selectedTnaId.value)
  if (!numId || !historyData.value) return
  if (loadedProgramNodes.value.has(progId) || loadedSections.value.has('all')) return

  const nextLoading = new Set(loadingProgramNodes.value)
  nextLoading.add(progId)
  loadingProgramNodes.value = nextLoading

  try {
    const { data } = await apiClient.get(`/tna/${numId}/history`, {
      params: { section: 'program_node', program_id: progId }
    })
    historyData.value.classes = mergeById(historyData.value.classes, data.classes || [])
    historyData.value.enrollments = mergeById(historyData.value.enrollments, data.enrollments || [])
    historyData.value.transactions = mergeById(historyData.value.transactions, data.transactions || [])

    const nextLoaded = new Set(loadedProgramNodes.value)
    nextLoaded.add(progId)
    loadedProgramNodes.value = nextLoaded
  } catch (err) {
    console.error('Failed to lazy-load program node:', err)
  } finally {
    const afterLoading = new Set(loadingProgramNodes.value)
    afterLoading.delete(progId)
    loadingProgramNodes.value = afterLoading
  }
}

async function ensureFullHistoryLoaded() {
  const numId = Number(selectedTnaId.value)
  if (!numId || !historyData.value) return
  if (loadedSections.value.has('all')) return

  exportingFullData.value = true
  try {
    const { data } = await apiClient.get(`/tna/${numId}/history`, {
      params: { section: 'all' }
    })
    historyData.value = {
      proposal: data.proposal || historyData.value.proposal,
      summary: data.summary || historyData.value.summary,
      programs: data.programs || historyData.value.programs,
      classes: data.classes || [],
      enrollments: data.enrollments || [],
      budget_transfers: data.budget_transfers || [],
      transactions: data.transactions || [],
      milestones: data.milestones || []
    }
    loadedSections.value = new Set(['overview', 'programs', 'classes', 'participants', 'finance', 'timeline', 'all'])
    loadedProgramNodes.value = new Set((historyData.value.programs || []).map(p => p.id))
  } finally {
    exportingFullData.value = false
  }
}

function onSelectTnaChange(val) {
  selectedTnaId.value = val ? Number(val) : ''
  if (selectedTnaId.value) {
    loadTnaHistory(selectedTnaId.value)
  } else {
    historyData.value = null
    emit('select-tna', null)
  }
}

function clearSelection() {
  selectedTnaId.value = ''
  historyData.value = null
  loadedSections.value = new Set()
  loadedProgramNodes.value = new Set()
  errorMessage.value = ''
  emit('select-tna', null)
}

async function toggleExpandProgram(progId) {
  const next = new Set(expandedProgramIds.value)
  if (next.has(progId)) {
    next.delete(progId)
    expandedProgramIds.value = next
  } else {
    next.add(progId)
    expandedProgramIds.value = next
    await ensureProgramNodeLoaded(progId)
  }
}

async function expandAllPrograms() {
  await ensureFullHistoryLoaded()
  expandedProgramIds.value = new Set((historyData.value?.programs || []).map(p => p.id))
}

function collapseAllPrograms() {
  expandedProgramIds.value = new Set()
}

watch(activeSubTab, (tab) => {
  if (['classes', 'participants', 'finance', 'timeline'].includes(tab)) {
    ensureSectionLoaded(tab)
  }
})

watch(() => props.initialProposalId, (newVal) => {
  const parsed = newVal ? Number(newVal) : ''
  if (parsed && parsed !== Number(selectedTnaId.value)) {
    selectedTnaId.value = parsed
    loadTnaHistory(parsed)
  }
})

onMounted(async () => {
  await fetchTnaOptions()
  if (selectedTnaId.value) {
    await loadTnaHistory(selectedTnaId.value)
  }
})

// Computed Structured Data
const proposal = computed(() => historyData.value?.proposal || null)
const summary = computed(() => historyData.value?.summary || {})
const programs = computed(() => historyData.value?.programs || [])
const classes = computed(() => historyData.value?.classes || [])
const enrollments = computed(() => historyData.value?.enrollments || [])
const budgetTransfers = computed(() => historyData.value?.budget_transfers || [])
const transactions = computed(() => historyData.value?.transactions || [])
const milestones = computed(() => historyData.value?.milestones || [])

const classesByProgramId = computed(() => {
  const map = {}
  classes.value.forEach(cls => {
    const pid = cls.program_id || 'unlinked'
    if (!map[pid]) map[pid] = []
    map[pid].push(cls)
  })
  return map
})

const enrollmentsByClassId = computed(() => {
  const map = {}
  enrollments.value.forEach(enr => {
    const cid = enr.training_class_id
    if (!map[cid]) map[cid] = []
    map[cid].push(enr)
  })
  return map
})

const transactionsByProgramId = computed(() => {
  const map = {}
  transactions.value.forEach(trx => {
    const pid = trx.training_program_id || trx.training_class?.program_id || 'unlinked'
    if (!map[pid]) map[pid] = []
    map[pid].push(trx)
  })
  return map
})

const filteredMilestones = computed(() => {
  if (stageFilter.value === 'ALL') return milestones.value
  if (stageFilter.value === 'TNA') return milestones.value.filter(m => m.stage === 'TNA' || m.stage === 'TNA_APPROVAL')
  if (stageFilter.value === 'PROGRAM') return milestones.value.filter(m => m.stage === 'PROGRAM' || m.stage === 'PROGRAM_APPROVAL')
  return milestones.value.filter(m => m.stage === stageFilter.value)
})

function resolvePicNames(cls) {
  if (Array.isArray(cls.pic_users) && cls.pic_users.length > 0) {
    return cls.pic_users.map(u => u.name).join(', ')
  }
  return cls.pic_name || '-'
}

// Sub-table columns (fully reactive to EN/ID)
const programColumns = computed(() => [
  { key: 'program_code', label: l('Program Code', 'Kode Program'), sortable: true, width: '130px' },
  { key: 'title', label: l('Program Title & Category', 'Judul Program & Kategori'), sortable: true },
  { key: 'facilitator', label: l('Facilitator', 'Fasilitator'), sortable: true },
  { key: 'start_date', label: l('Schedule', 'Jadwal'), sortable: true, align: 'center' },
  { key: 'total_budget', label: l('Budget Ceiling', 'Pagu Anggaran'), sortable: true, align: 'right', format: v => formatRupiah(v) },
  { key: 'realization_amount', label: l('Realization', 'Realisasi'), sortable: true, align: 'right', format: v => formatRupiah(v) },
  { key: 'status', label: l('Status', 'Status'), sortable: true, align: 'center' }
])

const classColumns = computed(() => [
  { key: 'class_code', label: l('Class Code', 'Kode Kelas'), sortable: true, width: '140px' },
  { key: 'batch_name', label: l('Class Name & Program', 'Nama Kelas & Program'), sortable: true },
  { key: 'pic_display', label: l('Person in Charge', 'Penanggung Jawab'), sortable: true },
  { key: 'trainer_name', label: l('Instructor', 'Pengajar'), sortable: true },
  { key: 'start_date', label: l('Schedule', 'Jadwal'), sortable: true, align: 'center' },
  { key: 'enrollments_count', label: l('Participants', 'Peserta'), sortable: true, align: 'center' },
  { key: 'dual_control_status', label: l('Status', 'Status'), sortable: true, align: 'center' }
])

const classRows = computed(() =>
  classes.value.map(c => ({
    ...c,
    pic_display: resolvePicNames(c),
    program_title: c.program?.title || '-'
  }))
)

const participantColumns = computed(() => [
  { key: 'nik', label: 'NIK', sortable: true, width: '110px' },
  { key: 'participant_name', label: l('Participant & Unit', 'Nama Peserta & Unit'), sortable: true },
  { key: 'class_display', label: l('Class & Program', 'Kelas & Program'), sortable: true },
  { key: 'attendance_percentage', label: l('Attendance', 'Kehadiran'), sortable: true, align: 'center' },
  { key: 'pre_test_score', label: 'Pre-Test', sortable: true, align: 'center' },
  { key: 'post_test_score', label: 'Post-Test', sortable: true, align: 'center' },
  { key: 'final_score', label: l('Final Score', 'Nilai Akhir'), sortable: true, align: 'center' },
  { key: 'completion_status', label: l('Result', 'Kelulusan'), sortable: true, align: 'center' },
  { key: 'certificate_number', label: l('E-Certificate', 'E-Sertifikat'), sortable: true }
])

const participantRows = computed(() =>
  enrollments.value.map(e => ({
    ...e,
    class_display: e.training_class?.batch_name || '-',
    program_display: e.training_class?.program?.title || '-'
  }))
)

// ============================================================================
// EXPORT ENGINE: CSV, MULTI-SHEET EXCEL (.XLSX), AND EXECUTIVE PDF
// ============================================================================
function buildFlattenedLineageRows() {
  if (!proposal.value) return []
  const p = proposal.value
  const rows = []

  rows.push({
    stage: l('1. TNA Document', '1. Dokumen TNA'),
    code: p.proposal_code,
    parent_code: '-',
    name: `${l('Annual TNA', 'TNA Tahunan')} ${p.year} (${p.department || 'Bank Wide'})`,
    actor: p.proposer?.name || '-',
    schedule: formatDate(p.created_at),
    budget: Number(p.total_budget_requested || 0),
    realization: Number(p.realization_amount || 0),
    status: `${formatStatusLabel(p.status)} (${p.tna_status || 'Aktif'})`,
    notes: p.strategic_objective || '-'
  })

  ;(p.items || []).forEach((item, idx) => {
    rows.push({
      stage: l('2. Planned TNA Item', '2. Item Rencana TNA'),
      code: `ITEM-${idx + 1}`,
      parent_code: p.proposal_code,
      name: item.recommended_program || item.competency_gap || '-',
      actor: item.target_audience || '-',
      schedule: item.execution_quarter || '-',
      budget: Number(item.budget ?? item.estimated_cost ?? 0),
      realization: Number(item.realization_amount || 0),
      status: item.urgency || '-',
      notes: `${item.category_name || item.category?.name || '-'} / ${item.sub_category_name || item.sub_category?.name || '-'}`
    })
  })

  budgetTransfers.value.forEach(bt => {
    rows.push({
      stage: l('3. TNA Budget Transfer', '3. Transfer Anggaran TNA'),
      code: bt.transfer_code,
      parent_code: p.proposal_code,
      name: `${bt.source_program_name} -> ${bt.destination_program_name}`,
      actor: bt.transferred_by?.name || '-',
      schedule: formatDateTime(bt.transferred_at || bt.created_at),
      budget: Number(bt.transfer_amount || 0),
      realization: Number(bt.dest_budget_after || 0),
      status: formatStatusLabel(bt.status),
      notes: bt.reason || '-'
    })
  })

  programs.value.forEach(prog => {
    rows.push({
      stage: l('4. Training Program', '4. Program Pelatihan'),
      code: prog.program_code,
      parent_code: p.proposal_code,
      name: prog.title,
      actor: prog.facilitator || prog.creator?.name || '-',
      schedule: `${formatDate(prog.start_date)} - ${formatDate(prog.end_date)}`,
      budget: Number(prog.total_budget || 0),
      realization: Number(prog.realization_amount || 0),
      status: formatStatusLabel(prog.status),
      notes: `${prog.category || '-'} • ${prog.program_type || 'In-House'}`
    })
  })

  classes.value.forEach(cls => {
    rows.push({
      stage: l('5. Training Class', '5. Kelas Pelatihan'),
      code: cls.class_code,
      parent_code: cls.program?.program_code || p.proposal_code,
      name: cls.batch_name,
      actor: `${l('Person in Charge', 'Penanggung Jawab')}: ${resolvePicNames(cls)} | ${l('Instructor', 'Pengajar')}: ${cls.trainer_name || '-'}`,
      schedule: `${formatDate(cls.start_date)} - ${formatDate(cls.end_date)}`,
      budget: 0,
      realization: 0,
      status: formatStatusLabel(cls.dual_control_status),
      notes: `${cls.method || '-'} • ${cls.location_or_url || '-'} • ${cls.enrollments_count || 0}/${cls.is_unlimited || !cls.max_quota ? l('Unlimited', 'Tanpa Batas') : cls.max_quota} ${l('Participants', 'Peserta')}`
    })
  })

  enrollments.value.forEach(enr => {
    rows.push({
      stage: l('6. Class Participant', '6. Peserta Kelas'),
      code: enr.nik || enr.participant_code || '-',
      parent_code: enr.training_class?.class_code || '-',
      name: `${enr.participant_name || '-'} (${enr.department || '-'})`,
      actor: enr.position || '-',
      schedule: enr.certificate_issued_at ? formatDate(enr.certificate_issued_at) : '-',
      budget: 0,
      realization: Number(enr.final_score || 0),
      status: formatStatusLabel(enr.completion_status),
      notes: `${l('Attendance', 'Kehadiran')}: ${enr.attendance_percentage ?? 0}% | Pre: ${enr.pre_test_score ?? '-'} | Post: ${enr.post_test_score ?? '-'} | Cert: ${enr.certificate_number || '-'}`
    })
  })

  transactions.value.forEach(trx => {
    rows.push({
      stage: l('7. Financial Transaction', '7. Transaksi Keuangan'),
      code: trx.trx_number,
      parent_code: trx.training_class?.class_code || trx.training_program?.program_code || p.proposal_code,
      name: trx.description,
      actor: trx.maker?.name || '-',
      schedule: formatDate(trx.created_at),
      budget: Number(trx.amount || 0),
      realization: ['APPROVED', 'DISBURSED'].includes(trx.status) ? Number(trx.amount || 0) : 0,
      status: formatStatusLabel(trx.status),
      notes: `${trx.category || '-'} (${trx.claim_scope || 'STANDARD'})`
    })
  })

  return rows
}

async function handleExportCsv() {
  if (!proposal.value) return
  await ensureFullHistoryLoaded()
  const rows = buildFlattenedLineageRows()
  const headers = [
    l('Stage', 'Tahapan'),
    l('Reference Code', 'Kode Referensi'),
    l('Parent Code', 'Kode Induk'),
    l('Title / Description', 'Judul / Uraian'),
    l('Person in Charge / Facilitator / Unit', 'Penanggung Jawab / Fasilitator / Unit'),
    l('Schedule / Date', 'Jadwal / Tanggal'),
    l('Budget / Amount (IDR)', 'Anggaran / Nominal (Rp)'),
    l('Realization / Final Score', 'Realisasi / Nilai Akhir'),
    l('Status', 'Status'),
    l('Details & Notes', 'Rincian & Catatan')
  ]

  const escapeCsv = val => `"${String(val ?? '').replace(/"/g, '""')}"`
  const lines = [
    headers.map(escapeCsv).join(','),
    ...rows.map(r => [
      r.stage,
      r.code,
      r.parent_code,
      r.name,
      r.actor,
      r.schedule,
      r.budget,
      r.realization,
      r.status,
      r.notes
    ].map(escapeCsv).join(','))
  ]

  const blob = new Blob(['\uFEFF' + lines.join('\r\n')], { type: 'text/csv;charset=utf-8;' })
  const url = URL.createObjectURL(blob)
  const a = document.createElement('a')
  a.href = url
  a.download = `BWS_TNA_History_${proposal.value.proposal_code}_${proposal.value.year}.csv`
  document.body.appendChild(a)
  a.click()
  setTimeout(() => {
    document.body.removeChild(a)
    URL.revokeObjectURL(url)
  }, 150)
}

async function handleExportExcel() {
  if (!proposal.value) return
  exportingExcel.value = true
  try {
    await ensureFullHistoryLoaded()
    const XLSX = await import('xlsx')
    const wb = XLSX.utils.book_new()
    const p = proposal.value
    const s = summary.value

    // Sheet 1: Executive Summary
    const summaryRows = [
      [l('BWS LIS — TNA HISTORY & EXECUTION REPORT', 'BWS LIS — LAPORAN RIWAYAT TNA')],
      [l('Exported At', 'Waktu Ekspor'), formatDateTime(new Date().toISOString())],
      [],
      [l('TNA Code', 'Kode TNA'), p.proposal_code],
      [l('Fiscal Year', 'Tahun Anggaran'), p.year],
      [l('Department / Scope', 'Unit / Cakupan'), p.department || 'Bank Wide'],
      [l('Approval Status', 'Status Persetujuan'), formatStatusLabel(p.status)],
      [l('Cycle Status', 'Status Siklus'), p.tna_status || 'Aktif'],
      [l('Proposer', 'Pengaju'), p.proposer?.name || '-'],
      [l('Budget Projection (IDR)', 'Proyeksi Anggaran (Rp)'), Number(s.tna_budget_requested || 0)],
      [l('Approved Budget (IDR)', 'Anggaran Disetujui (Rp)'), Number(s.tna_budget_approved || 0)],
      [l('Realization Amount (IDR)', 'Total Realisasi (Rp)'), Number(s.tna_realization_amount || 0)],
      [l('Remaining Budget (IDR)', 'Sisa Anggaran (Rp)'), Number(s.tna_remaining_budget || 0)],
      [],
      [l('Total Planned TNA Items', 'Total Item Rencana TNA'), s.tna_items_count || 0],
      [l('Total Budget Transfers', 'Total Transfer Anggaran'), s.budget_transfers_count || 0],
      [l('Total Training Programs', 'Total Program Pelatihan'), s.programs_count || 0],
      [l('Total Training Classes', 'Total Kelas Pelatihan'), s.classes_count || 0],
      [l('Total Participants', 'Total Peserta Terdaftar'), s.participants_count || 0],
      [l('Total Passed Participants', 'Total Peserta Lulus'), s.passed_participants_count || 0],
      [l('Total E-Certificates Issued', 'Total E-Sertifikat Terbit'), s.certificates_issued_count || 0],
      [l('Total Financial Claims', 'Total Transaksi Keuangan'), s.transactions_count || 0]
    ]
    XLSX.utils.book_append_sheet(wb, XLSX.utils.aoa_to_sheet(summaryRows), l('1. Summary', '1. Ringkasan'))

    // Sheet 2: Planned TNA Items
    const itemSheet = (p.items || []).map((it, idx) => ({
      No: idx + 1,
      [l('Category', 'Kategori')]: it.category_name || it.category?.name || '-',
      [l('Sub-Category', 'Sub-Kategori')]: it.sub_category_name || it.sub_category?.name || '-',
      [l('Recommended Program', 'Rekomendasi Program')]: it.recommended_program || '-',
      [l('Competency Gap', 'Kesenjangan Kompetensi')]: it.competency_gap || '-',
      [l('Target Audience', 'Sasaran Peserta')]: it.target_audience || '-',
      [l('Target Pax', 'Target Peserta')]: Number(it.target_participants_count || 0),
      [l('Quarter', 'Kuartal')]: it.execution_quarter || '-',
      [l('Budget (IDR)', 'Anggaran (Rp)')]: Number(it.budget ?? it.estimated_cost ?? 0),
      [l('Realization (IDR)', 'Realisasi (Rp)')]: Number(it.realization_amount || 0)
    }))
    XLSX.utils.book_append_sheet(
      wb,
      XLSX.utils.json_to_sheet(itemSheet.length ? itemSheet : [{ Info: l('No items', 'Tidak ada item') }]),
      l('2. TNA Items', '2. Item TNA')
    )

    // Sheet 3: Programs
    const progSheet = programs.value.map((pr, idx) => ({
      No: idx + 1,
      [l('Program Code', 'Kode Program')]: pr.program_code,
      [l('Program Title', 'Judul Program')]: pr.title,
      [l('Category', 'Kategori')]: pr.bi_category || pr.category || '-',
      [l('Program Type', 'Jenis Program')]: pr.program_type || '-',
      [l('Facilitator', 'Fasilitator')]: pr.facilitator || '-',
      [l('Start Date', 'Tanggal Mulai')]: formatDate(pr.start_date),
      [l('End Date', 'Tanggal Selesai')]: formatDate(pr.end_date),
      [l('Budget Ceiling (IDR)', 'Pagu Anggaran (Rp)')]: Number(pr.total_budget || 0),
      [l('Realization (IDR)', 'Realisasi (Rp)')]: Number(pr.realization_amount || 0),
      [l('Status', 'Status')]: formatStatusLabel(pr.status)
    }))
    XLSX.utils.book_append_sheet(
      wb,
      XLSX.utils.json_to_sheet(progSheet.length ? progSheet : [{ Info: l('No programs', 'Belum ada program') }]),
      l('3. Programs', '3. Program')
    )

    // Sheet 4: Classes & PIC
    const clsSheet = classes.value.map((cl, idx) => ({
      No: idx + 1,
      [l('Class Code', 'Kode Kelas')]: cl.class_code,
      [l('Class Name', 'Nama Kelas')]: cl.batch_name,
      [l('Program Code', 'Kode Program')]: cl.program?.program_code || '-',
      [l('Program Title', 'Judul Program')]: cl.program?.title || '-',
      [l('Person in Charge', 'Penanggung Jawab')]: resolvePicNames(cl),
      [l('Instructor', 'Pengajar')]: cl.trainer_name || '-',
      [l('Method', 'Metode')]: cl.method || '-',
      [l('Location', 'Lokasi')]: cl.location_or_url || '-',
      [l('Start Date', 'Tanggal Mulai')]: formatDate(cl.start_date),
      [l('End Date', 'Tanggal Selesai')]: formatDate(cl.end_date),
      [l('Enrolled', 'Peserta Terdaftar')]: Number(cl.enrollments_count || 0),
      [l('Max Quota', 'Kuota')]: (cl.is_unlimited || !cl.max_quota) ? l('Unlimited', 'Tanpa Batas') : Number(cl.max_quota),
      [l('Status', 'Status')]: formatStatusLabel(cl.dual_control_status)
    }))
    XLSX.utils.book_append_sheet(
      wb,
      XLSX.utils.json_to_sheet(clsSheet.length ? clsSheet : [{ Info: l('No classes', 'Belum ada kelas') }]),
      l('4. Classes', '4. Kelas')
    )

    // Sheet 5: Participants & Scores
    const partSheet = enrollments.value.map((en, idx) => ({
      No: idx + 1,
      NIK: en.nik || '-',
      [l('Participant Name', 'Nama Peserta')]: en.participant_name || '-',
      [l('Department', 'Unit Kerja')]: en.department || '-',
      [l('Position', 'Jabatan')]: en.position || '-',
      [l('Class Code', 'Kode Kelas')]: en.training_class?.class_code || '-',
      [l('Class Name', 'Nama Kelas')]: en.training_class?.batch_name || '-',
      [l('Program', 'Program')]: en.training_class?.program?.title || '-',
      [l('Attendance (%)', 'Kehadiran (%)')]: Number(en.attendance_percentage || 0),
      'Pre-Test': en.pre_test_score ?? '-',
      'Post-Test': en.post_test_score ?? '-',
      [l('Task Score', 'Nilai Tugas')]: en.task_score ?? '-',
      [l('Final Score', 'Nilai Akhir')]: en.final_score ?? '-',
      [l('Completion Status', 'Status Kelulusan')]: formatStatusLabel(en.completion_status),
      [l('E-Certificate Number', 'Nomor E-Sertifikat')]: en.certificate_number || '-'
    }))
    XLSX.utils.book_append_sheet(
      wb,
      XLSX.utils.json_to_sheet(partSheet.length ? partSheet : [{ Info: l('No participants', 'Belum ada peserta') }]),
      l('5. Participants', '5. Peserta')
    )

    // Sheet 6: Budget Transfers & Finance
    const finSheet = [
      ...budgetTransfers.value.map(bt => ({
        [l('Record Type', 'Jenis Transaksi')]: l('Budget Transfer', 'Transfer Anggaran'),
        [l('Code', 'Kode')]: bt.transfer_code,
        [l('Date', 'Tanggal')]: formatDateTime(bt.transferred_at || bt.created_at),
        [l('Description', 'Keterangan')]: `${bt.source_program_name} -> ${bt.destination_program_name} (${bt.reason || '-'})`,
        [l('Amount (IDR)', 'Nominal (Rp)')]: Number(bt.transfer_amount || 0),
        [l('Actor', 'Pelaksana')]: bt.transferred_by?.name || '-',
        [l('Status', 'Status')]: formatStatusLabel(bt.status)
      })),
      ...transactions.value.map(tr => ({
        [l('Record Type', 'Jenis Transaksi')]: l('Financial Claim', 'Klaim Keuangan'),
        [l('Code', 'Kode')]: tr.trx_number,
        [l('Date', 'Tanggal')]: formatDateTime(tr.created_at),
        [l('Description', 'Keterangan')]: `${tr.category || '-'}: ${tr.description || '-'}`,
        [l('Amount (IDR)', 'Nominal (Rp)')]: Number(tr.amount || 0),
        [l('Actor', 'Pelaksana')]: tr.maker?.name || '-',
        [l('Status', 'Status')]: formatStatusLabel(tr.status)
      }))
    ]
    XLSX.utils.book_append_sheet(
      wb,
      XLSX.utils.json_to_sheet(finSheet.length ? finSheet : [{ Info: l('No financial records', 'Belum ada mutasi/klaim') }]),
      l('6. Finance', '6. Keuangan')
    )

    // Sheet 7: Chronological Milestones
    const timeSheet = milestones.value.map((m, idx) => ({
      No: idx + 1,
      [l('Timestamp', 'Waktu')]: formatDateTime(m.timestamp),
      [l('Stage', 'Tahapan')]: stageBadgeMeta(m.stage).label,
      [l('Code', 'Kode')]: m.code || '-',
      [l('Activity', 'Aktivitas')]: locale.value === 'en' ? m.title_en : m.title_id,
      [l('Detail', 'Rincian')]: locale.value === 'en' ? m.detail_en : m.detail_id,
      [l('Actor', 'Pelaksana')]: m.actor || '-',
      [l('Status', 'Status')]: formatStatusLabel(m.status)
    }))
    XLSX.utils.book_append_sheet(
      wb,
      XLSX.utils.json_to_sheet(timeSheet.length ? timeSheet : [{ Info: '-' }]),
      l('7. Timeline', '7. Kronologi')
    )

    XLSX.writeFile(wb, `BWS_TNA_History_${p.proposal_code}_${p.year}.xlsx`)
  } finally {
    exportingExcel.value = false
  }
}

function escapeHtml(val) {
  return String(val ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
}

async function handleExportPdf() {
  if (!proposal.value) return
  await ensureFullHistoryLoaded()
  const p = proposal.value
  const s = summary.value

  const progRowsHtml = programs.value.length
    ? programs.value.map((pr, i) => `
      <tr>
        <td class="center">${i + 1}</td>
        <td class="mono">${escapeHtml(pr.program_code)}</td>
        <td><strong>${escapeHtml(pr.title)}</strong><br/><span class="sub">${escapeHtml(pr.bi_category || pr.category || '-')}</span></td>
        <td>${escapeHtml(pr.facilitator || '-')}</td>
        <td class="center">${escapeHtml(formatDate(pr.start_date))} - ${escapeHtml(formatDate(pr.end_date))}</td>
        <td class="right mono">${escapeHtml(formatRupiah(pr.total_budget))}</td>
        <td class="right mono">${escapeHtml(formatRupiah(pr.realization_amount))}</td>
        <td class="center">${escapeHtml(formatStatusLabel(pr.status))}</td>
      </tr>`).join('')
    : `<tr><td colspan="8" class="center muted">${escapeHtml(l('No training programs recorded.', 'Belum ada program pelatihan terdaftar.'))}</td></tr>`

  const clsRowsHtml = classes.value.length
    ? classes.value.map((cl, i) => `
      <tr>
        <td class="center">${i + 1}</td>
        <td class="mono">${escapeHtml(cl.class_code)}</td>
        <td><strong>${escapeHtml(cl.batch_name)}</strong><br/><span class="sub">${escapeHtml(cl.program?.title || '-')}</span></td>
        <td>${escapeHtml(resolvePicNames(cl))}</td>
        <td>${escapeHtml(cl.trainer_name || '-')}</td>
        <td class="center">${escapeHtml(formatDate(cl.start_date))} - ${escapeHtml(formatDate(cl.end_date))}</td>
        <td class="center mono">${cl.enrollments_count || 0} / ${(cl.is_unlimited || !cl.max_quota) ? escapeHtml(l('Unlimited', 'Tanpa Batas')) : cl.max_quota}</td>
        <td class="center">${escapeHtml(formatStatusLabel(cl.dual_control_status))}</td>
      </tr>`).join('')
    : `<tr><td colspan="8" class="center muted">${escapeHtml(l('No training classes recorded.', 'Belum ada kelas pelatihan terdaftar.'))}</td></tr>`

  const partRowsHtml = enrollments.value.length
    ? enrollments.value.map((en, i) => `
      <tr>
        <td class="center">${i + 1}</td>
        <td class="mono">${escapeHtml(en.nik || '-')}</td>
        <td><strong>${escapeHtml(en.participant_name || '-')}</strong><br/><span class="sub">${escapeHtml(en.department || '-')}</span></td>
        <td>${escapeHtml(en.training_class?.batch_name || '-')}</td>
        <td class="center mono">${Number(en.attendance_percentage || 0)}%</td>
        <td class="center mono">${en.pre_test_score ?? '-'} / ${en.post_test_score ?? '-'}</td>
        <td class="center mono"><strong>${en.final_score ?? '-'}</strong></td>
        <td class="center">${escapeHtml(formatStatusLabel(en.completion_status))}</td>
        <td class="mono">${escapeHtml(en.certificate_number || '-')}</td>
      </tr>`).join('')
    : `<tr><td colspan="9" class="center muted">${escapeHtml(l('No participants recorded.', 'Belum ada peserta terdaftar.'))}</td></tr>`

  const transferRowsHtml = budgetTransfers.value.length
    ? budgetTransfers.value.map((bt, i) => `
      <tr>
        <td class="center">${i + 1}</td>
        <td class="mono">${escapeHtml(bt.transfer_code)}</td>
        <td>${escapeHtml(formatDateTime(bt.transferred_at || bt.created_at))}</td>
        <td>${escapeHtml(bt.source_program_name)} &rarr; ${escapeHtml(bt.destination_program_name)}</td>
        <td class="right mono">${escapeHtml(formatRupiah(bt.transfer_amount))}</td>
        <td>${escapeHtml(bt.reason || '-')}</td>
        <td class="center">${escapeHtml(formatStatusLabel(bt.status))}</td>
      </tr>`).join('')
    : `<tr><td colspan="7" class="center muted">${escapeHtml(l('No budget transfers recorded.', 'Tidak ada riwayat transfer anggaran.'))}</td></tr>`

  const trxRowsHtml = transactions.value.length
    ? transactions.value.map((tr, i) => `
      <tr>
        <td class="center">${i + 1}</td>
        <td class="mono">${escapeHtml(tr.trx_number)}</td>
        <td>${escapeHtml(formatDate(tr.created_at))}</td>
        <td>${escapeHtml(tr.category || '-')}</td>
        <td>${escapeHtml(tr.description || '-')}</td>
        <td class="right mono">${escapeHtml(formatRupiah(tr.amount))}</td>
        <td class="center">${escapeHtml(formatStatusLabel(tr.status))}</td>
      </tr>`).join('')
    : `<tr><td colspan="7" class="center muted">${escapeHtml(l('No financial claims recorded.', 'Belum ada transaksi klaim biaya.'))}</td></tr>`

  const html = `<!DOCTYPE html>
<html>
<head>
  <meta charset="utf-8" />
  <title>BWS_TNA_History_${escapeHtml(p.proposal_code)}_${escapeHtml(p.year)}</title>
  <style>
    @page { size: A4 landscape; margin: 12mm; }
    * { box-sizing: border-box; }
    body { font-family: 'Segoe UI', Arial, sans-serif; color: #0f172a; font-size: 10px; margin: 0; padding: 16px; }
    .header { display: flex; justify-content: space-between; align-items: flex-start; border-bottom: 3px solid #002855; padding-bottom: 10px; margin-bottom: 14px; }
    .brand { color: #002855; font-size: 16px; font-weight: 800; letter-spacing: 0.3px; }
    .subtitle { color: #0067AC; font-size: 11px; font-weight: 700; margin-top: 2px; }
    .meta { text-align: right; font-size: 9.5px; color: #475569; }
    .kpis { display: grid; grid-template-columns: repeat(6, 1fr); gap: 8px; margin-bottom: 14px; }
    .kpi { border: 1px solid #cbd5e1; border-radius: 8px; padding: 8px 10px; background: #f8fafc; }
    .kpi-label { font-size: 8.5px; text-transform: uppercase; color: #64748b; font-weight: 700; }
    .kpi-val { font-size: 12px; font-weight: 800; color: #002855; margin-top: 3px; }
    h2 { font-size: 11px; color: #002855; text-transform: uppercase; border-left: 4px solid #0067AC; padding-left: 8px; margin: 14px 0 6px; }
    table { width: 100%; border-collapse: collapse; margin-bottom: 10px; }
    th { background: #002855; color: #ffffff; font-weight: 700; text-align: left; padding: 6px 7px; font-size: 9px; border: 1px solid #002855; }
    td { padding: 5px 7px; border: 1px solid #e2e8f0; vertical-align: top; font-size: 9px; }
    tr:nth-child(even) td { background: #f8fafc; }
    .center { text-align: center; }
    .right { text-align: right; }
    .mono { font-family: Consolas, monospace; }
    .sub { color: #64748b; font-size: 8.5px; }
    .muted { color: #94a3b8; padding: 12px; }
    .footer { margin-top: 18px; padding-top: 8px; border-top: 1px solid #cbd5e1; display: flex; justify-content: space-between; color: #64748b; font-size: 8.5px; }
  </style>
</head>
<body>
  <div class="header">
    <div>
      <div class="brand">BANK WOORI SAUDARA — LEARNING INTEGRATED SYSTEM (LIS)</div>
      <div class="subtitle">${escapeHtml(l('TNA EXECUTION & LINEAGE HISTORY REPORT', 'LAPORAN RIWAYAT TNA'))}</div>
    </div>
    <div class="meta">
      <div><strong>${escapeHtml(p.proposal_code)}</strong> • ${escapeHtml(l('Fiscal Year', 'Tahun Anggaran'))} ${escapeHtml(p.year)}</div>
      <div>${escapeHtml(l('Status', 'Status'))}: ${escapeHtml(formatStatusLabel(p.status))} (${escapeHtml(p.tna_status || 'Aktif')})</div>
      <div>${escapeHtml(l('Printed At', 'Dicetak Pada'))}: ${escapeHtml(formatDateTime(new Date().toISOString()))}</div>
    </div>
  </div>

  <div class="kpis">
    <div class="kpi"><div class="kpi-label">${escapeHtml(l('TNA Budget Ceiling', 'Pagu Anggaran TNA'))}</div><div class="kpi-val">${escapeHtml(formatRupiah(s.tna_budget_requested))}</div></div>
    <div class="kpi"><div class="kpi-label">${escapeHtml(l('Budget Realization', 'Realisasi Anggaran'))}</div><div class="kpi-val">${escapeHtml(formatRupiah(s.tna_realization_amount))}</div></div>
    <div class="kpi"><div class="kpi-label">${escapeHtml(l('Planned Items / Transfers', 'Item TNA / Transfer'))}</div><div class="kpi-val">${s.tna_items_count || 0} / ${s.budget_transfers_count || 0}</div></div>
    <div class="kpi"><div class="kpi-label">${escapeHtml(l('Training Programs', 'Program Pelatihan'))}</div><div class="kpi-val">${s.programs_count || 0} (${s.approved_programs_count || 0} OK)</div></div>
    <div class="kpi"><div class="kpi-label">${escapeHtml(l('Classes & Sessions', 'Kelas & Sesi'))}</div><div class="kpi-val">${s.classes_count || 0} / ${s.sessions_count || 0}</div></div>
    <div class="kpi"><div class="kpi-label">${escapeHtml(l('Participants / Passed / Certs', 'Peserta / Lulus / Sertifikat'))}</div><div class="kpi-val">${s.participants_count || 0} / ${s.passed_participants_count || 0} / ${s.certificates_issued_count || 0}</div></div>
  </div>

  <h2>1. ${escapeHtml(l('Training Programs Under This TNA', 'Daftar Program Pelatihan Terkait TNA'))}</h2>
  <table>
    <thead>
      <tr>
        <th class="center" style="width:32px">No</th>
        <th style="width:105px">${escapeHtml(l('Program Code', 'Kode Program'))}</th>
        <th>${escapeHtml(l('Program Title & Category', 'Judul Program & Kategori'))}</th>
        <th>${escapeHtml(l('Facilitator', 'Fasilitator'))}</th>
        <th class="center" style="width:130px">${escapeHtml(l('Schedule', 'Jadwal'))}</th>
        <th class="right" style="width:110px">${escapeHtml(l('Budget Ceiling', 'Pagu Anggaran'))}</th>
        <th class="right" style="width:110px">${escapeHtml(l('Realization', 'Realisasi'))}</th>
        <th class="center" style="width:85px">${escapeHtml(l('Status', 'Status'))}</th>
      </tr>
    </thead>
    <tbody>${progRowsHtml}</tbody>
  </table>

  <h2>2. ${escapeHtml(l('Training Classes & Person in Charge', 'Daftar Kelas Pelatihan & Penanggung Jawab'))}</h2>
  <table>
    <thead>
      <tr>
        <th class="center" style="width:32px">No</th>
        <th style="width:115px">${escapeHtml(l('Class Code', 'Kode Kelas'))}</th>
        <th>${escapeHtml(l('Class Name & Parent Program', 'Nama Kelas & Program Induk'))}</th>
        <th>${escapeHtml(l('Person in Charge', 'Penanggung Jawab'))}</th>
        <th>${escapeHtml(l('Instructor', 'Pengajar'))}</th>
        <th class="center" style="width:130px">${escapeHtml(l('Schedule', 'Jadwal'))}</th>
        <th class="center" style="width:70px">${escapeHtml(l('Pax', 'Peserta'))}</th>
        <th class="center" style="width:85px">${escapeHtml(l('Status', 'Status'))}</th>
      </tr>
    </thead>
    <tbody>${clsRowsHtml}</tbody>
  </table>

  <h2>3. ${escapeHtml(l('Participants, Evaluations & E-Certificates', 'Daftar Peserta, Nilai & E-Sertifikat'))}</h2>
  <table>
    <thead>
      <tr>
        <th class="center" style="width:32px">No</th>
        <th style="width:85px">NIK</th>
        <th>${escapeHtml(l('Participant & Department', 'Nama Peserta & Unit'))}</th>
        <th>${escapeHtml(l('Class Name', 'Nama Kelas'))}</th>
        <th class="center" style="width:65px">${escapeHtml(l('Attend.', 'Hadir'))}</th>
        <th class="center" style="width:80px">Pre / Post</th>
        <th class="center" style="width:65px">${escapeHtml(l('Final', 'Akhir'))}</th>
        <th class="center" style="width:80px">${escapeHtml(l('Result', 'Hasil'))}</th>
        <th style="width:130px">${escapeHtml(l('E-Certificate', 'E-Sertifikat'))}</th>
      </tr>
    </thead>
    <tbody>${partRowsHtml}</tbody>
  </table>

  <h2>4. ${escapeHtml(l('TNA Budget Transfers', 'Riwayat Transfer Anggaran TNA'))}</h2>
  <table>
    <thead>
      <tr>
        <th class="center" style="width:32px">No</th>
        <th style="width:120px">${escapeHtml(l('Transfer Code', 'Kode Transfer'))}</th>
        <th style="width:120px">${escapeHtml(l('Timestamp', 'Waktu'))}</th>
        <th>${escapeHtml(l('Source -> Destination Program', 'Program Asal -> Tujuan'))}</th>
        <th class="right" style="width:115px">${escapeHtml(l('Amount', 'Nominal'))}</th>
        <th>${escapeHtml(l('Notes / Justification', 'Alasan / Catatan'))}</th>
        <th class="center" style="width:85px">${escapeHtml(l('Status', 'Status'))}</th>
      </tr>
    </thead>
    <tbody>${transferRowsHtml}</tbody>
  </table>

  <h2>5. ${escapeHtml(l('Downstream Financial Claims & Vouchers', 'Realisasi Transaksi Klaim Keuangan'))}</h2>
  <table>
    <thead>
      <tr>
        <th class="center" style="width:32px">No</th>
        <th style="width:120px">${escapeHtml(l('Voucher No.', 'No. Voucher'))}</th>
        <th style="width:95px">${escapeHtml(l('Date', 'Tanggal'))}</th>
        <th style="width:130px">${escapeHtml(l('Category', 'Kategori'))}</th>
        <th>${escapeHtml(l('Description', 'Keterangan'))}</th>
        <th class="right" style="width:115px">${escapeHtml(l('Amount', 'Nominal'))}</th>
        <th class="center" style="width:85px">${escapeHtml(l('Status', 'Status'))}</th>
      </tr>
    </thead>
    <tbody>${trxRowsHtml}</tbody>
  </table>

  <div class="footer">
    <span>Bank Woori Saudara — Human Capital Learning &amp; Development</span>
    <span>${escapeHtml(p.proposal_code)} • ${escapeHtml(l('TNA History Report', 'Laporan Riwayat TNA'))}</span>
  </div>
</body>
</html>`

  const win = window.open('', '_blank', 'width=1200,height=850')
  if (!win) return
  win.document.open()
  win.document.write(html)
  win.document.close()
  win.focus()
  setTimeout(() => {
    win.print()
  }, 300)
}
</script>

<template>
  <div class="space-y-6 w-full">
    <!-- STEP 1: MANDATORY TNA SELECTOR CARD -->
    <div class="bg-white rounded-3xl p-6 border border-gray-100 shadow-2xs space-y-4">
      <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-4">
        <div class="flex items-start gap-3">
          <div class="w-11 h-11 rounded-2xl bg-[#EBF4FC] text-[#0067AC] flex items-center justify-center shrink-0">
            <History class="w-5 h-5" />
          </div>
          <div>
            <h2 class="text-base font-extrabold text-[#002855]">
              {{ $l('TNA History & Lineage', 'Riwayat TNA') }}
            </h2>
            <p class="text-xs text-gray-500 mt-0.5">
              {{ $l(
                'Select a TNA document first to trace all related planned items, budget transfers, work programs, classes, participants, certificates, and financial claims.',
                'Pilih dokumen TNA terlebih dahulu untuk menelusuri seluruh item rencana, transfer anggaran, program pelatihan, kelas, peserta, sertifikat, hingga klaim keuangan.'
              ) }}
            </p>
          </div>
        </div>

        <!-- Export Toolbar (Enabled only when a TNA history is loaded) -->
        <div v-if="proposal" class="flex flex-wrap items-center gap-2">
          <button
            type="button"
            @click="handleExportPdf"
            class="px-3.5 py-2 rounded-xl bg-[#002855] hover:bg-[#001d3d] text-white text-xs font-bold flex items-center gap-1.5 shadow-2xs transition cursor-pointer"
          >
            <Printer class="w-3.5 h-3.5" />
            <span>{{ $l('Export PDF', 'Ekspor PDF') }}</span>
          </button>
          <button
            type="button"
            :disabled="exportingExcel"
            @click="handleExportExcel"
            class="px-3.5 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold flex items-center gap-1.5 shadow-2xs transition cursor-pointer disabled:opacity-50"
          >
            <FileSpreadsheet class="w-3.5 h-3.5" />
            <span>{{ exportingExcel ? $l('Exporting...', 'Mengekspor...') : $l('Export Excel (.xlsx)', 'Ekspor Excel (.xlsx)') }}</span>
          </button>
          <button
            type="button"
            @click="handleExportCsv"
            class="px-3.5 py-2 rounded-xl bg-white hover:bg-blue-50 text-[#0067AC] border border-[#0067AC]/30 text-xs font-bold flex items-center gap-1.5 shadow-2xs transition cursor-pointer"
          >
            <Download class="w-3.5 h-3.5" />
            <span>{{ $l('Export CSV', 'Ekspor CSV') }}</span>
          </button>
        </div>
      </div>

      <!-- TNA Picker Row -->
      <div class="bg-[#F8FAFC] p-4 rounded-2xl border border-gray-200/80 flex flex-col md:flex-row items-stretch md:items-end gap-3">
        <div class="grow min-w-0">
          <label class="block text-xs font-bold text-[#002855] mb-1.5">
            {{ $l('Select TNA Document (Required)', 'Pilih Dokumen TNA (Wajib Diisi)') }} <span class="text-rose-500">*</span>
          </label>
          <AppSearchableSelect
            :model-value="selectedTnaId"
            :options="tnaSelectOptions"
            :disabled="optionsLoading"
            :placeholder="optionsLoading ? $l('Loading TNA documents...', 'Memuat daftar dokumen TNA...') : $l('-- Choose Fiscal Year / TNA Document --', '-- Pilih Tahun Anggaran / Dokumen TNA --')"
            :search-placeholder="$l('Search TNA code, fiscal year, or unit...', 'Cari kode TNA, tahun anggaran, atau unit...')"
            input-class="bg-white border-gray-300 text-xs font-bold text-gray-900 py-2.5"
            @update:model-value="onSelectTnaChange"
          />
        </div>

        <div class="flex items-center gap-2 shrink-0">
          <button
            type="button"
            :disabled="!selectedTnaId || historyLoading"
            @click="loadTnaHistory(selectedTnaId)"
            class="px-4 py-2.5 rounded-xl bg-[#0067AC] hover:bg-[#00558F] text-white text-xs font-bold flex items-center gap-1.5 transition cursor-pointer disabled:opacity-50"
          >
            <RefreshCw class="w-3.5 h-3.5" :class="{ 'animate-spin': historyLoading }" />
            <span>{{ $l('Load History', 'Tampilkan Riwayat') }}</span>
          </button>
          <button
            v-if="selectedTnaId"
            type="button"
            @click="clearSelection"
            class="px-3.5 py-2.5 rounded-xl bg-white hover:bg-gray-100 text-gray-600 border border-gray-300 text-xs font-bold flex items-center gap-1 transition cursor-pointer"
          >
            <X class="w-3.5 h-3.5" />
            <span>{{ $l('Reset', 'Atur Ulang') }}</span>
          </button>
        </div>
      </div>

      <div v-if="errorMessage" class="bg-rose-50 border border-rose-200 text-rose-700 px-4 py-3 rounded-2xl text-xs font-semibold">
        {{ errorMessage }}
      </div>
    </div>

    <!-- EMPTY GATE STATE WHEN NO TNA IS SELECTED -->
    <div
      v-if="!selectedTnaId && !historyLoading"
      class="bg-white rounded-3xl p-12 border border-dashed border-gray-300 text-center space-y-3"
    >
      <div class="w-14 h-14 rounded-2xl bg-[#EBF4FC] text-[#0067AC] flex items-center justify-center mx-auto">
        <Compass class="w-7 h-7" />
      </div>
      <h3 class="text-sm font-extrabold text-[#002855]">
        {{ $l('Select a TNA Document Above to View History', 'Pilih Dokumen TNA di Atas untuk Melihat Riwayat') }}
      </h3>
      <p class="text-xs text-gray-500 max-w-lg mx-auto leading-relaxed">
        {{ $l(
          'Once a TNA document is selected, the complete lineage of planned items, budget reallocations, training programs, class batches, participants, certificates, financial claims, and export options (PDF, Excel, CSV) will appear here.',
          'Setelah dokumen TNA dipilih, seluruh jejak relasi mulai dari item rencana TNA, transfer anggaran, program pelatihan, angkatan kelas, peserta, e-sertifikat, klaim biaya, beserta tombol unduh laporan (PDF, Excel, CSV) akan ditampilkan di sini.'
        ) }}
      </p>
    </div>

    <!-- LOADING STATE -->
    <div
      v-else-if="historyLoading"
      class="bg-white rounded-3xl p-12 border border-gray-100 shadow-2xs text-center space-y-3"
    >
      <div class="inline-block animate-spin w-8 h-8 border-4 border-[#0067AC] border-t-transparent rounded-full"></div>
      <p class="text-xs font-semibold text-gray-500">
        {{ $l('Loading TNA history...', 'Memuat riwayat TNA...') }}
      </p>
    </div>

    <!-- STEP 2: LOADED TNA END-TO-END HISTORY -->
    <template v-else-if="proposal">
      <!-- TNA Document Header Banner & KPI Cards -->
      <div class="bg-gradient-to-r from-[#002855] via-[#003876] to-[#00558F] rounded-3xl p-6 text-white shadow-sm space-y-5">
        <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-4">
          <div class="space-y-1">
            <div class="flex flex-wrap items-center gap-2">
              <span class="px-2.5 py-0.5 rounded-full bg-white/15 text-sky-200 font-mono text-xs font-bold border border-white/20">
                {{ proposal.proposal_code }}
              </span>
              <span class="px-2.5 py-0.5 rounded-full bg-amber-400 text-slate-950 text-[11px] font-extrabold">
                {{ $l('Fiscal Year', 'Tahun Anggaran') }} {{ proposal.year }}
              </span>
              <span class="px-2.5 py-0.5 rounded-full bg-emerald-400/20 text-emerald-200 border border-emerald-300/30 text-[11px] font-bold">
                {{ formatStatusLabel(proposal.status) }} • {{ proposal.tna_status || 'Aktif' }}
              </span>
            </div>
            <h3 class="text-lg font-extrabold tracking-tight pt-1">
              {{ $l(`Annual Training Needs Analysis (TNA) — ${proposal.year}`, `Dokumen Induk Analisis Kebutuhan Pelatihan (TNA) — ${proposal.year}`) }}
            </h3>
            <p class="text-xs text-blue-100/85">
              {{ $l('Proposer', 'Pengaju') }}: <span class="font-bold text-white">{{ proposal.proposer?.name || '-' }}</span>
              • {{ $l('Scope', 'Cakupan') }}: <span class="font-bold text-white">{{ proposal.department || 'Bank Wide' }}</span>
              • {{ $l('Created', 'Dibuat') }}: <span class="font-bold text-white">{{ formatDate(proposal.created_at) }}</span>
            </p>
          </div>

          <button
            type="button"
            @click="emit('open-tna-detail', proposal.id)"
            class="px-4 py-2 rounded-xl bg-white/15 hover:bg-white/25 border border-white/25 text-white text-xs font-bold flex items-center gap-1.5 self-start lg:self-auto transition cursor-pointer"
          >
            <Eye class="w-3.5 h-3.5" />
            <span>{{ $l('Open TNA Document', 'Buka Dokumen TNA') }}</span>
          </button>
        </div>

        <!-- 6 Upstream-to-Downstream KPI Cards -->
        <div class="grid grid-cols-2 md:grid-cols-3 xl:grid-cols-6 gap-3">
          <div class="bg-white/10 border border-white/15 rounded-2xl p-3.5">
            <p class="text-[10px] font-bold uppercase tracking-wider text-sky-200">{{ $l('1. TNA Ceiling', '1. Pagu TNA') }}</p>
            <p class="text-sm font-extrabold font-mono mt-1">{{ formatRupiah(summary.tna_budget_requested) }}</p>
            <p class="text-[10px] text-blue-100/80 mt-0.5">{{ summary.tna_items_count || 0 }} {{ $l('Planned Items', 'Item Rencana') }}</p>
          </div>
          <div class="bg-white/10 border border-white/15 rounded-2xl p-3.5">
            <p class="text-[10px] font-bold uppercase tracking-wider text-sky-200">{{ $l('2. Budget Transfers', '2. Transfer Anggaran') }}</p>
            <p class="text-sm font-extrabold font-mono mt-1">{{ summary.budget_transfers_count || 0 }}x</p>
            <p class="text-[10px] text-blue-100/80 mt-0.5">{{ formatRupiah(summary.budget_transferred_total) }}</p>
          </div>
          <div class="bg-white/10 border border-white/15 rounded-2xl p-3.5">
            <p class="text-[10px] font-bold uppercase tracking-wider text-sky-200">{{ $l('3. Work Programs', '3. Program Kerja') }}</p>
            <p class="text-sm font-extrabold font-mono mt-1">{{ summary.programs_count || 0 }} {{ $l('Programs', 'Program') }}</p>
            <p class="text-[10px] text-blue-100/80 mt-0.5">{{ summary.approved_programs_count || 0 }} {{ $l('Approved', 'Disetujui') }}</p>
          </div>
          <div class="bg-white/10 border border-white/15 rounded-2xl p-3.5">
            <p class="text-[10px] font-bold uppercase tracking-wider text-sky-200">{{ $l('4. Classes & Sessions', '4. Kelas & Sesi') }}</p>
            <p class="text-sm font-extrabold font-mono mt-1">{{ summary.classes_count || 0 }} {{ $l('Classes', 'Kelas') }}</p>
            <p class="text-[10px] text-blue-100/80 mt-0.5">{{ summary.sessions_count || 0 }} {{ $l('Sessions', 'Sesi Materi') }}</p>
          </div>
          <div class="bg-white/10 border border-white/15 rounded-2xl p-3.5">
            <p class="text-[10px] font-bold uppercase tracking-wider text-sky-200">{{ $l('5. Participants & Certs', '5. Peserta & Sertifikat') }}</p>
            <p class="text-sm font-extrabold font-mono mt-1">{{ summary.participants_count || 0 }} {{ $l('Pax', 'Peserta') }}</p>
            <p class="text-[10px] text-blue-100/80 mt-0.5">{{ summary.passed_participants_count || 0 }} {{ $l('Passed', 'Lulus') }} • {{ summary.certificates_issued_count || 0 }} {{ $l('Certs', 'Sertifikat') }}</p>
          </div>
          <div class="bg-white/10 border border-white/15 rounded-2xl p-3.5">
            <p class="text-[10px] font-bold uppercase tracking-wider text-sky-200">{{ $l('6. Financial Claims', '6. Klaim Keuangan') }}</p>
            <p class="text-sm font-extrabold font-mono mt-1">{{ formatRupiah(summary.transactions_approved_total) }}</p>
            <p class="text-[10px] text-blue-100/80 mt-0.5">{{ summary.transactions_count || 0 }} {{ $l('Vouchers', 'Voucher Klaim') }}</p>
          </div>
        </div>
      </div>

      <!-- Navigation Sub-Tabs -->
      <div class="flex items-center gap-1.5 p-1.5 bg-white border border-gray-200/80 rounded-2xl shadow-2xs overflow-x-auto">
        <button
          type="button"
          @click="activeSubTab = 'lineage'"
          class="px-3.5 py-2 rounded-xl text-xs font-bold transition flex items-center gap-1.5 shrink-0 cursor-pointer"
          :class="activeSubTab === 'lineage' ? 'bg-[#0067AC] text-white shadow-2xs' : 'text-gray-600 hover:bg-gray-100'"
        >
          <Layers class="w-3.5 h-3.5" />
          <span>{{ $l('Lineage Tree', 'Pohon Relasi TNA') }}</span>
        </button>
        <button
          type="button"
          @click="activeSubTab = 'programs'"
          class="px-3.5 py-2 rounded-xl text-xs font-bold transition flex items-center gap-1.5 shrink-0 cursor-pointer"
          :class="activeSubTab === 'programs' ? 'bg-[#0067AC] text-white shadow-2xs' : 'text-gray-600 hover:bg-gray-100'"
        >
          <Building2 class="w-3.5 h-3.5" />
          <span>{{ $l('Programs', 'Program') }} ({{ programs.length }})</span>
        </button>
        <button
          type="button"
          @click="activeSubTab = 'classes'"
          class="px-3.5 py-2 rounded-xl text-xs font-bold transition flex items-center gap-1.5 shrink-0 cursor-pointer"
          :class="activeSubTab === 'classes' ? 'bg-[#0067AC] text-white shadow-2xs' : 'text-gray-600 hover:bg-gray-100'"
        >
          <GraduationCap class="w-3.5 h-3.5" />
          <span>{{ $l('Classes & Person in Charge', 'Kelas & Penanggung Jawab') }} ({{ summary.classes_count ?? classes.length }})</span>
        </button>
        <button
          type="button"
          @click="activeSubTab = 'participants'"
          class="px-3.5 py-2 rounded-xl text-xs font-bold transition flex items-center gap-1.5 shrink-0 cursor-pointer"
          :class="activeSubTab === 'participants' ? 'bg-[#0067AC] text-white shadow-2xs' : 'text-gray-600 hover:bg-gray-100'"
        >
          <Users class="w-3.5 h-3.5" />
          <span>{{ $l('Participants & Certificates', 'Peserta & Sertifikat') }} ({{ summary.participants_count ?? enrollments.length }})</span>
        </button>
        <button
          type="button"
          @click="activeSubTab = 'finance'"
          class="px-3.5 py-2 rounded-xl text-xs font-bold transition flex items-center gap-1.5 shrink-0 cursor-pointer"
          :class="activeSubTab === 'finance' ? 'bg-[#0067AC] text-white shadow-2xs' : 'text-gray-600 hover:bg-gray-100'"
        >
          <Wallet class="w-3.5 h-3.5" />
          <span>{{ $l('Transfers & Claims', 'Transfer & Klaim') }} ({{ (summary.budget_transfers_count ?? budgetTransfers.length) + (summary.transactions_count ?? transactions.length) }})</span>
        </button>
        <button
          type="button"
          @click="activeSubTab = 'timeline'"
          class="px-3.5 py-2 rounded-xl text-xs font-bold transition flex items-center gap-1.5 shrink-0 cursor-pointer"
          :class="activeSubTab === 'timeline' ? 'bg-[#0067AC] text-white shadow-2xs' : 'text-gray-600 hover:bg-gray-100'"
        >
          <Clock class="w-3.5 h-3.5" />
          <span>{{ $l('Activity Timeline', 'Riwayat Aktivitas') }}<template v-if="milestones.length"> ({{ milestones.length }})</template></span>
        </button>
      </div>

      <!-- TAB 1: END-TO-END LINEAGE TREE (HULU KE HILIR) -->
      <div v-if="activeSubTab === 'lineage'" class="space-y-4">
        <div class="bg-white rounded-3xl p-6 border border-gray-100 shadow-2xs space-y-4">
          <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 pb-3 border-b border-gray-100">
            <div>
              <h3 class="text-sm font-extrabold text-[#002855]">
                {{ $l('TNA Execution Hierarchy', 'Hierarki Eksekusi (TNA → Program → Kelas → Peserta & Biaya)') }}
              </h3>
              <p class="text-[11px] text-gray-500">
                {{ $l('Click any program card to expand its child classes, Person in Charge, enrolled participants, and financial vouchers.', 'Klik kartu program untuk membuka daftar kelas, penanggung jawab, peserta terdaftar, serta klaim biaya di bawahnya.') }}
              </p>
            </div>
            <div v-if="programs.length > 0" class="flex items-center gap-2 text-xs">
              <button type="button" @click="expandAllPrograms" class="px-3 py-1.5 rounded-xl bg-gray-100 hover:bg-gray-200 text-gray-700 font-bold cursor-pointer">
                {{ $l('Expand All', 'Buka Semua') }}
              </button>
              <button type="button" @click="collapseAllPrograms" class="px-3 py-1.5 rounded-xl bg-gray-100 hover:bg-gray-200 text-gray-700 font-bold cursor-pointer">
                {{ $l('Collapse All', 'Tutup Semua') }}
              </button>
            </div>
          </div>

          <div v-if="programs.length === 0" class="py-10 text-center text-xs text-gray-400 font-semibold">
            {{ $l('No training programs have been created from this TNA document yet.', 'Belum ada program pelatihan yang dibuat dari dokumen TNA ini.') }}
          </div>

          <!-- Program Nodes -->
          <div v-else class="space-y-3">
            <div
              v-for="prog in programs"
              :key="prog.id"
              class="rounded-2xl border border-gray-200 overflow-hidden bg-[#F8FAFC]/60"
            >
              <!-- Program Header Row -->
              <div
                @click="toggleExpandProgram(prog.id)"
                class="p-4 bg-white hover:bg-blue-50/30 transition flex flex-col lg:flex-row lg:items-center justify-between gap-3 cursor-pointer"
              >
                <div class="flex items-start gap-3 min-w-0">
                  <div class="mt-0.5 text-[#0067AC] shrink-0">
                    <ChevronDown v-if="expandedProgramIds.has(prog.id)" class="w-4 h-4" />
                    <ChevronRight v-else class="w-4 h-4" />
                  </div>
                  <div class="min-w-0">
                    <div class="flex flex-wrap items-center gap-2">
                      <span class="font-mono text-xs font-extrabold text-[#0067AC]">{{ prog.program_code }}</span>
                      <span class="px-2 py-0.5 rounded-full text-[10px] font-bold border" :class="statusBadgeClass(prog.status)">
                        {{ formatStatusLabel(prog.status) }}
                      </span>
                      <span class="text-[10px] font-semibold text-gray-500">
                        {{ prog.bi_category || prog.category || '-' }}
                      </span>
                    </div>
                    <p class="text-sm font-extrabold text-gray-900 mt-0.5">{{ prog.title }}</p>
                    <p class="text-[11px] text-gray-500 mt-0.5">
                      {{ $l('Facilitator', 'Fasilitator') }}: <span class="font-semibold text-gray-700">{{ prog.facilitator || '-' }}</span>
                      • {{ $l('Schedule', 'Jadwal') }}: <span class="font-mono">{{ formatDate(prog.start_date) }} – {{ formatDate(prog.end_date) }}</span>
                    </p>
                  </div>
                </div>

                <div class="flex flex-wrap items-center gap-3 shrink-0 text-xs">
                  <div class="text-right">
                    <p class="text-[10px] text-gray-400 font-bold uppercase">{{ $l('Ceiling / Realization', 'Pagu / Realisasi') }}</p>
                    <p class="font-mono font-extrabold text-[#002855]">
                      {{ formatRupiah(prog.total_budget) }}
                      <span class="text-emerald-700">/ {{ formatRupiah(prog.realization_amount) }}</span>
                    </p>
                  </div>
                  <span class="px-2.5 py-1 rounded-xl bg-[#EBF4FC] text-[#0067AC] font-bold text-[11px]">
                    {{ prog.classes_count ?? (classesByProgramId[prog.id] || []).length }} {{ $l('Classes', 'Kelas') }}
                  </span>
                  <button
                    type="button"
                    @click.stop="emit('open-program-detail', prog.id)"
                    class="px-3 py-1.5 rounded-xl border border-gray-200 bg-white hover:bg-gray-50 text-[#0067AC] font-bold text-[11px] flex items-center gap-1 cursor-pointer"
                  >
                    <Eye class="w-3.5 h-3.5" />
                    <span>{{ $l('Program', 'Program') }}</span>
                  </button>
                </div>
              </div>

              <!-- Expanded Children: Classes -> Participants + Program Claims -->
              <div v-if="expandedProgramIds.has(prog.id)" class="p-4 border-t border-gray-200 space-y-3 pl-6 sm:pl-10">
                <div v-if="loadingProgramNodes.has(prog.id)" class="py-4 flex items-center gap-2 text-xs text-[#0067AC] font-semibold">
                  <RefreshCw class="w-3.5 h-3.5 animate-spin" />
                  <span>{{ $l('Loading classes & participants...', 'Memuat data kelas & peserta...') }}</span>
                </div>
                <div v-else-if="!(classesByProgramId[prog.id] || []).length" class="text-xs text-gray-400 italic py-2">
                  {{ $l('No class batches opened under this program yet.', 'Belum ada angkatan kelas yang dibuka pada program ini.') }}
                </div>

                <!-- Class Cards -->
                <div
                  v-for="cls in (classesByProgramId[prog.id] || [])"
                  :key="cls.id"
                  class="bg-white rounded-2xl border border-gray-200 p-4 space-y-3 shadow-2xs"
                >
                  <div class="flex flex-col md:flex-row md:items-center justify-between gap-2">
                    <div>
                      <div class="flex flex-wrap items-center gap-2">
                        <span class="px-2 py-0.5 rounded-lg bg-emerald-50 text-emerald-700 font-mono text-[11px] font-bold border border-emerald-200">
                          {{ cls.class_code }}
                        </span>
                        <span class="text-xs font-extrabold text-gray-900">{{ cls.batch_name }}</span>
                        <span class="px-2 py-0.5 rounded-full text-[10px] font-bold border" :class="statusBadgeClass(cls.dual_control_status)">
                          {{ formatStatusLabel(cls.dual_control_status) }}
                        </span>
                      </div>
                      <div class="flex flex-wrap items-center gap-x-4 gap-y-1 text-[11px] text-gray-500 mt-1">
                        <span class="inline-flex items-center gap-1">
                          <UserCheck class="w-3.5 h-3.5 text-[#0067AC]" />
                          <span>{{ $l('Person in Charge', 'Penanggung Jawab') }}: <strong class="text-gray-800">{{ resolvePicNames(cls) }}</strong></span>
                        </span>
                        <span class="inline-flex items-center gap-1">
                          <MapPin class="w-3.5 h-3.5 text-gray-400" />
                          <span>{{ cls.method }} • {{ cls.location_or_url || '-' }}</span>
                        </span>
                        <span class="font-mono">{{ formatDate(cls.start_date) }} – {{ formatDate(cls.end_date) }}</span>
                      </div>
                    </div>

                    <div class="flex items-center gap-2 shrink-0">
                      <span class="px-2.5 py-1 rounded-xl bg-gray-100 text-gray-700 font-mono text-[11px] font-bold">
                        {{ (enrollmentsByClassId[cls.id] || []).length }} / {{ (cls.is_unlimited || !cls.max_quota) ? $l('Unlimited', 'Tanpa Batas') : cls.max_quota }} {{ $l('Participants', 'Peserta') }}
                      </span>
                      <button
                        type="button"
                        @click="emit('open-class-detail', cls.id)"
                        class="px-3 py-1.5 rounded-xl bg-[#EBF4FC] hover:bg-[#d6eaf8] text-[#0067AC] font-bold text-[11px] flex items-center gap-1 cursor-pointer"
                      >
                        <Eye class="w-3.5 h-3.5" />
                        <span>{{ $l('Class Detail', 'Detail Kelas') }}</span>
                      </button>
                    </div>
                  </div>

                  <!-- Participants Mini-List inside Class -->
                  <div v-if="(enrollmentsByClassId[cls.id] || []).length > 0" class="overflow-x-auto rounded-xl border border-gray-100">
                    <table class="w-full text-[11px] text-left border-collapse">
                      <thead class="bg-gray-50 text-gray-600 font-bold border-b border-gray-100">
                        <tr>
                          <th class="py-2 px-3">NIK</th>
                          <th class="py-2 px-3">{{ $l('Participant', 'Peserta') }}</th>
                          <th class="py-2 px-3">{{ $l('Department', 'Unit Kerja') }}</th>
                          <th class="py-2 px-3 text-center">{{ $l('Attendance', 'Kehadiran') }}</th>
                          <th class="py-2 px-3 text-center">Pre / Post</th>
                          <th class="py-2 px-3 text-center">{{ $l('Final Score', 'Nilai Akhir') }}</th>
                          <th class="py-2 px-3 text-center">{{ $l('Result', 'Kelulusan') }}</th>
                          <th class="py-2 px-3">{{ $l('E-Certificate', 'E-Sertifikat') }}</th>
                        </tr>
                      </thead>
                      <tbody class="divide-y divide-gray-100">
                        <tr v-for="enr in enrollmentsByClassId[cls.id]" :key="enr.id" class="hover:bg-gray-50/60">
                          <td class="py-2 px-3 font-mono font-bold text-[#0067AC]">{{ enr.nik || '-' }}</td>
                          <td class="py-2 px-3 font-semibold text-gray-900">
                            <span class="block truncate max-w-[180px]">{{ enr.participant_name }}</span>
                          </td>
                          <td class="py-2 px-3 text-gray-600">
                            <span class="block truncate max-w-[160px]">{{ enr.department || '-' }}</span>
                          </td>
                          <td class="py-2 px-3 text-center font-mono">{{ Number(enr.attendance_percentage || 0) }}%</td>
                          <td class="py-2 px-3 text-center font-mono">{{ enr.pre_test_score ?? '-' }} / {{ enr.post_test_score ?? '-' }}</td>
                          <td class="py-2 px-3 text-center font-mono font-bold text-gray-900">{{ enr.final_score ?? '-' }}</td>
                          <td class="py-2 px-3 text-center">
                            <span class="px-2 py-0.5 rounded-full text-[10px] font-bold border" :class="statusBadgeClass(enr.completion_status)">
                              {{ formatStatusLabel(enr.completion_status) }}
                            </span>
                          </td>
                          <td class="py-2 px-3 font-mono text-[10px] text-emerald-700 font-bold">
                            <span class="block truncate max-w-[140px]">{{ enr.certificate_number || '-' }}</span>
                          </td>
                        </tr>
                      </tbody>
                    </table>
                  </div>
                </div>

                <!-- Program Financial Claims Summary -->
                <div v-if="(transactionsByProgramId[prog.id] || []).length > 0" class="bg-amber-50/50 rounded-2xl border border-amber-200/70 p-3.5 space-y-2">
                  <p class="text-[11px] font-extrabold text-amber-900 flex items-center gap-1.5">
                    <Wallet class="w-3.5 h-3.5 text-amber-700" />
                    <span>{{ $l('Linked Financial Claims / Vouchers', 'Klaim Biaya / Voucher Keuangan Terkait') }} ({{ (transactionsByProgramId[prog.id] || []).length }})</span>
                  </p>
                  <div class="grid grid-cols-1 md:grid-cols-2 gap-2">
                    <div
                      v-for="trx in transactionsByProgramId[prog.id]"
                      :key="trx.id"
                      class="bg-white rounded-xl p-2.5 border border-amber-200/60 flex items-center justify-between gap-2 text-[11px]"
                    >
                      <div class="min-w-0">
                        <p class="font-mono font-bold text-[#0067AC]">{{ trx.trx_number }}</p>
                        <p class="text-gray-700 font-semibold truncate">{{ trx.description }}</p>
                      </div>
                      <div class="text-right shrink-0">
                        <p class="font-mono font-extrabold text-gray-900">{{ formatRupiah(trx.amount) }}</p>
                        <span class="px-2 py-0.5 rounded-full text-[9px] font-bold border" :class="statusBadgeClass(trx.status)">
                          {{ formatStatusLabel(trx.status) }}
                        </span>
                      </div>
                    </div>
                  </div>
                </div>
              </div>
            </div>
          </div>
        </div>
      </div>

      <!-- TAB 2: PROGRAMS TABLE -->
      <div v-else-if="activeSubTab === 'programs'">
        <DataTable
          :data="programs"
          :columns="programColumns"
          :show-selection="false"
          :export-filename="`tna_${proposal.proposal_code}_programs`"
        >
          <template #cell-program_code="{ row }">
            <span class="font-mono font-bold text-[#0067AC]">{{ row.program_code }}</span>
          </template>
          <template #cell-title="{ row }">
            <div class="max-w-[260px]">
              <p class="font-bold text-gray-900 truncate">{{ row.title }}</p>
              <p class="text-[10px] text-gray-400 truncate">{{ row.bi_category || row.category || '-' }}</p>
            </div>
          </template>
          <template #cell-facilitator="{ row }">
            <span class="block truncate max-w-[180px]">{{ row.facilitator || '-' }}</span>
          </template>
          <template #cell-start_date="{ row }">
            <span class="font-mono text-[11px]">{{ formatDate(row.start_date) }} – {{ formatDate(row.end_date) }}</span>
          </template>
          <template #cell-status="{ row }">
            <span class="px-2.5 py-0.5 rounded-full text-[10px] font-bold border" :class="statusBadgeClass(row.status)">
              {{ formatStatusLabel(row.status) }}
            </span>
          </template>
          <template #action="{ row }">
            <button
              type="button"
              @click="emit('open-program-detail', row.id)"
              class="px-3 py-1.5 rounded-xl bg-[#EBF4FC] hover:bg-[#d5e9f8] text-[#0067AC] text-[11px] font-bold inline-flex items-center gap-1 cursor-pointer"
            >
              <Eye class="w-3.5 h-3.5" />
              <span>{{ $l('Detail', 'Rincian') }}</span>
            </button>
          </template>
        </DataTable>
      </div>

      <!-- TAB 3: CLASSES & PIC TABLE -->
      <div v-else-if="activeSubTab === 'classes'">
        <div v-if="sectionLoading === 'classes'" class="bg-white rounded-3xl p-10 border border-gray-100 text-center space-y-2">
          <div class="inline-block animate-spin w-6 h-6 border-4 border-[#0067AC] border-t-transparent rounded-full"></div>
          <p class="text-xs text-gray-500 font-semibold">{{ $l('Loading class batches...', 'Memuat daftar kelas...') }}</p>
        </div>
        <DataTable
          v-else
          :data="classRows"
          :columns="classColumns"
          :show-selection="false"
          :export-filename="`tna_${proposal.proposal_code}_classes`"
        >
          <template #cell-class_code="{ row }">
            <span class="font-mono font-bold text-[#0067AC]">{{ row.class_code }}</span>
          </template>
          <template #cell-batch_name="{ row }">
            <div class="max-w-[240px]">
              <p class="font-bold text-gray-900 truncate">{{ row.batch_name }}</p>
              <p class="text-[10px] text-gray-400 truncate">{{ row.program_title }}</p>
            </div>
          </template>
          <template #cell-pic_display="{ row }">
            <span class="block truncate max-w-[190px] font-semibold text-gray-800">{{ row.pic_display }}</span>
          </template>
          <template #cell-trainer_name="{ row }">
            <span class="block truncate max-w-[180px]">{{ row.trainer_name || '-' }}</span>
          </template>
          <template #cell-start_date="{ row }">
            <span class="font-mono text-[11px]">{{ formatDate(row.start_date) }} – {{ formatDate(row.end_date) }}</span>
          </template>
          <template #cell-enrollments_count="{ row }">
            <span class="font-mono font-bold text-[#0067AC]">{{ row.enrollments_count || 0 }}</span>
            <span v-if="row.is_unlimited || !row.max_quota" class="font-bold text-emerald-600"> / {{ $l('Unlimited', 'Tanpa Batas') }}</span>
            <span v-else class="font-mono text-gray-400"> / {{ row.max_quota }}</span>
          </template>
          <template #cell-dual_control_status="{ row }">
            <span class="px-2.5 py-0.5 rounded-full text-[10px] font-bold border" :class="statusBadgeClass(row.dual_control_status)">
              {{ formatStatusLabel(row.dual_control_status) }}
            </span>
          </template>
          <template #action="{ row }">
            <button
              type="button"
              @click="emit('open-class-detail', row.id)"
              class="px-3 py-1.5 rounded-xl bg-[#EBF4FC] hover:bg-[#d5e9f8] text-[#0067AC] text-[11px] font-bold inline-flex items-center gap-1 cursor-pointer"
            >
              <Eye class="w-3.5 h-3.5" />
              <span>{{ $l('Detail', 'Rincian') }}</span>
            </button>
          </template>
        </DataTable>
      </div>

      <!-- TAB 4: PARTICIPANTS & CERTIFICATES TABLE -->
      <div v-else-if="activeSubTab === 'participants'">
        <div v-if="sectionLoading === 'participants'" class="bg-white rounded-3xl p-10 border border-gray-100 text-center space-y-2">
          <div class="inline-block animate-spin w-6 h-6 border-4 border-[#0067AC] border-t-transparent rounded-full"></div>
          <p class="text-xs text-gray-500 font-semibold">{{ $l('Loading participants & certificates...', 'Memuat daftar peserta & e-sertifikat...') }}</p>
        </div>
        <DataTable
          v-else
          :data="participantRows"
          :columns="participantColumns"
          :show-selection="false"
          :export-filename="`tna_${proposal.proposal_code}_participants`"
        >
          <template #cell-nik="{ row }">
            <span class="font-mono font-bold text-[#0067AC]">{{ row.nik || '-' }}</span>
          </template>
          <template #cell-participant_name="{ row }">
            <div class="max-w-[210px]">
              <p class="font-bold text-gray-900 truncate">{{ row.participant_name }}</p>
              <p class="text-[10px] text-gray-400 truncate">{{ row.department || '-' }} • {{ row.position || '-' }}</p>
            </div>
          </template>
          <template #cell-class_display="{ row }">
            <div class="max-w-[230px]">
              <p class="font-semibold text-gray-800 truncate">{{ row.class_display }}</p>
              <p class="text-[10px] text-gray-400 truncate">{{ row.program_display }}</p>
            </div>
          </template>
          <template #cell-attendance_percentage="{ row }">
            <span class="font-mono font-bold">{{ Number(row.attendance_percentage || 0) }}%</span>
          </template>
          <template #cell-completion_status="{ row }">
            <span class="px-2.5 py-0.5 rounded-full text-[10px] font-bold border" :class="statusBadgeClass(row.completion_status)">
              {{ formatStatusLabel(row.completion_status) }}
            </span>
          </template>
          <template #cell-certificate_number="{ row }">
            <span v-if="row.certificate_number" class="font-mono text-[11px] font-bold text-emerald-700 block truncate max-w-[160px]">
              {{ row.certificate_number }}
            </span>
            <span v-else class="text-gray-400 text-[11px]">-</span>
          </template>
        </DataTable>
      </div>

      <!-- TAB 5: BUDGET TRANSFERS & FINANCIAL CLAIMS -->
      <div v-else-if="activeSubTab === 'finance'" class="space-y-6">
        <div v-if="sectionLoading === 'finance'" class="bg-white rounded-3xl p-10 border border-gray-100 text-center space-y-2">
          <div class="inline-block animate-spin w-6 h-6 border-4 border-[#0067AC] border-t-transparent rounded-full"></div>
          <p class="text-xs text-gray-500 font-semibold">{{ $l('Loading budget transfers & claims...', 'Memuat data transfer anggaran & klaim biaya...') }}</p>
        </div>
        <template v-else>
        <!-- Budget Transfers Card -->
        <div class="bg-white rounded-3xl p-6 border border-gray-100 shadow-2xs space-y-4">
          <div class="flex items-center gap-2">
            <ArrowRightLeft class="w-4 h-4 text-[#0067AC]" />
            <h3 class="text-sm font-extrabold text-[#002855]">
              {{ $l('TNA Budget Reallocations', 'Riwayat Transfer Anggaran TNA') }} ({{ budgetTransfers.length }})
            </h3>
          </div>
          <div class="overflow-x-auto rounded-2xl border border-gray-200">
            <table class="w-full text-xs text-left border-collapse">
              <thead class="bg-[#F8FAFC] text-gray-700 font-bold border-b border-gray-200">
                <tr>
                  <th class="py-3 px-4">{{ $l('Transfer Code', 'Kode Transfer') }}</th>
                  <th class="py-3 px-4">{{ $l('Timestamp', 'Waktu') }}</th>
                  <th class="py-3 px-4">{{ $l('Source Program', 'Program Asal') }}</th>
                  <th class="py-3 px-4">{{ $l('Destination Program', 'Program Tujuan') }}</th>
                  <th class="py-3 px-4 text-right">{{ $l('Transfer Amount', 'Nominal Transfer') }}</th>
                  <th class="py-3 px-4">{{ $l('Reason', 'Alasan') }}</th>
                  <th class="py-3 px-4 text-center">{{ $l('Status', 'Status') }}</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-gray-100">
                <tr v-if="budgetTransfers.length === 0">
                  <td colspan="7" class="py-8 text-center text-gray-400">
                    {{ $l('No budget transfers recorded for this TNA.', 'Belum ada riwayat transfer anggaran pada TNA ini.') }}
                  </td>
                </tr>
                <tr v-for="bt in budgetTransfers" :key="bt.id" class="hover:bg-gray-50/60">
                  <td class="py-3 px-4 font-mono font-bold text-[#0067AC]">{{ bt.transfer_code }}</td>
                  <td class="py-3 px-4 whitespace-nowrap">{{ formatDateTime(bt.transferred_at || bt.created_at) }}</td>
                  <td class="py-3 px-4"><span class="block truncate max-w-[200px] font-semibold">{{ bt.source_program_name }}</span></td>
                  <td class="py-3 px-4"><span class="block truncate max-w-[200px] font-semibold">{{ bt.destination_program_name }}</span></td>
                  <td class="py-3 px-4 text-right font-mono font-extrabold text-gray-900">{{ formatRupiah(bt.transfer_amount) }}</td>
                  <td class="py-3 px-4"><span class="block truncate max-w-[220px] text-gray-600">{{ bt.reason || '-' }}</span></td>
                  <td class="py-3 px-4 text-center">
                    <span class="px-2.5 py-0.5 rounded-full text-[10px] font-bold border" :class="statusBadgeClass(bt.status)">
                      {{ formatStatusLabel(bt.status) }}
                    </span>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>

        <!-- Financial Vouchers Card -->
        <div class="bg-white rounded-3xl p-6 border border-gray-100 shadow-2xs space-y-4">
          <div class="flex items-center gap-2">
            <Wallet class="w-4 h-4 text-[#0067AC]" />
            <h3 class="text-sm font-extrabold text-[#002855]">
              {{ $l('Downstream Financial Claims & Vouchers', 'Realisasi Klaim Biaya & Voucher Keuangan') }} ({{ transactions.length }})
            </h3>
          </div>
          <div class="overflow-x-auto rounded-2xl border border-gray-200">
            <table class="w-full text-xs text-left border-collapse">
              <thead class="bg-[#F8FAFC] text-gray-700 font-bold border-b border-gray-200">
                <tr>
                  <th class="py-3 px-4">{{ $l('Voucher No.', 'No. Voucher') }}</th>
                  <th class="py-3 px-4">{{ $l('Date', 'Tanggal') }}</th>
                  <th class="py-3 px-4">{{ $l('Category', 'Kategori') }}</th>
                  <th class="py-3 px-4">{{ $l('Description & Linked Program', 'Keterangan & Program') }}</th>
                  <th class="py-3 px-4 text-right">{{ $l('Amount', 'Nominal') }}</th>
                  <th class="py-3 px-4">{{ $l('Submitted By', 'Diajukan Oleh') }}</th>
                  <th class="py-3 px-4 text-center">{{ $l('Status', 'Status') }}</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-gray-100">
                <tr v-if="transactions.length === 0">
                  <td colspan="7" class="py-8 text-center text-gray-400">
                    {{ $l('No financial claims recorded for programs/classes under this TNA.', 'Belum ada transaksi klaim biaya pada program/kelas di bawah TNA ini.') }}
                  </td>
                </tr>
                <tr v-for="trx in transactions" :key="trx.id" class="hover:bg-gray-50/60">
                  <td class="py-3 px-4 font-mono font-bold text-[#0067AC]">{{ trx.trx_number }}</td>
                  <td class="py-3 px-4 whitespace-nowrap">{{ formatDate(trx.created_at) }}</td>
                  <td class="py-3 px-4 font-semibold">{{ trx.category || '-' }}</td>
                  <td class="py-3 px-4">
                    <div class="max-w-[260px]">
                      <p class="font-bold text-gray-900 truncate">{{ trx.description }}</p>
                      <p class="text-[10px] text-gray-400 truncate">{{ trx.training_program?.title || trx.training_class?.batch_name || '-' }}</p>
                    </div>
                  </td>
                  <td class="py-3 px-4 text-right font-mono font-extrabold text-gray-900">{{ formatRupiah(trx.amount) }}</td>
                  <td class="py-3 px-4">{{ trx.maker?.name || '-' }}</td>
                  <td class="py-3 px-4 text-center">
                    <span class="px-2.5 py-0.5 rounded-full text-[10px] font-bold border" :class="statusBadgeClass(trx.status)">
                      {{ formatStatusLabel(trx.status) }}
                    </span>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>
        </template>
      </div>

      <!-- TAB 6: CHRONOLOGICAL HISTORY TIMELINE -->
      <div v-else-if="activeSubTab === 'timeline'" class="bg-white rounded-3xl p-6 border border-gray-100 shadow-2xs space-y-4">
        <div v-if="sectionLoading === 'timeline'" class="py-10 text-center space-y-2">
          <div class="inline-block animate-spin w-6 h-6 border-4 border-[#0067AC] border-t-transparent rounded-full"></div>
          <p class="text-xs text-gray-500 font-semibold">{{ $l('Loading activity timeline...', 'Memuat riwayat aktivitas...') }}</p>
        </div>
        <template v-else>
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 pb-3 border-b border-gray-100">
          <div>
            <h3 class="text-sm font-extrabold text-[#002855]">
              {{ $l('Creation & Authorization Activity Log', 'Riwayat Aktivitas Pembuatan & Otorisasi') }}
            </h3>
            <p class="text-[11px] text-gray-500">
              {{ $l('Ordered from newest to oldest across TNA, budget transfers, programs, classes, and financial vouchers.', 'Diurutkan dari aktivitas terbaru hingga awal pembuatan TNA.') }}
            </p>
          </div>

          <div class="flex flex-wrap items-center gap-1.5 text-[11px]">
            <Filter class="w-3.5 h-3.5 text-gray-400 mr-1" />
            <button
              v-for="opt in [
                { key: 'ALL', label: $l('All Stages', 'Semua Tahap') },
                { key: 'TNA', label: 'TNA' },
                { key: 'BUDGET_TRANSFER', label: $l('Transfers', 'Transfer') },
                { key: 'PROGRAM', label: $l('Programs', 'Program') },
                { key: 'CLASS', label: $l('Classes', 'Kelas') },
                { key: 'FINANCE', label: $l('Finance', 'Keuangan') }
              ]"
              :key="opt.key"
              type="button"
              @click="stageFilter = opt.key"
              class="px-2.5 py-1 rounded-full font-bold transition cursor-pointer"
              :class="stageFilter === opt.key ? 'bg-[#0067AC] text-white' : 'bg-gray-100 text-gray-600 hover:bg-gray-200'"
            >
              {{ opt.label }}
            </button>
          </div>
        </div>

        <div v-if="filteredMilestones.length === 0" class="py-10 text-center text-xs text-gray-400">
          {{ $l('No chronological events match the selected stage filter.', 'Tidak ada riwayat aktivitas pada filter tahapan ini.') }}
        </div>

        <div v-else class="relative pl-6 space-y-3 before:content-[''] before:absolute before:left-2.5 before:top-2 before:bottom-2 before:w-0.5 before:bg-gray-200">
          <div
            v-for="(item, idx) in filteredMilestones"
            :key="idx"
            class="relative bg-[#F8FAFC] hover:bg-blue-50/30 transition rounded-2xl p-4 border border-gray-200/80"
          >
            <span class="w-3 h-3 rounded-full bg-[#0067AC] ring-4 ring-white absolute -left-[21px] top-5"></span>
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
              <div class="flex flex-wrap items-center gap-2">
                <span class="px-2.5 py-0.5 rounded-full text-[10px] font-bold border" :class="stageBadgeMeta(item.stage).cls">
                  {{ stageBadgeMeta(item.stage).label }}
                </span>
                <span v-if="item.code" class="font-mono text-xs font-bold text-[#0067AC]">{{ item.code }}</span>
                <span class="px-2 py-0.5 rounded-full text-[10px] font-bold border" :class="statusBadgeClass(item.status)">
                  {{ formatStatusLabel(item.status) }}
                </span>
              </div>
              <span class="font-mono text-[11px] text-gray-500">{{ formatDateTime(item.timestamp) }}</span>
            </div>
            <p class="text-xs font-extrabold text-gray-900 mt-1.5">
              {{ locale === 'en' ? item.title_en : item.title_id }}
            </p>
            <p class="text-[11px] text-gray-600 mt-0.5">
              {{ locale === 'en' ? item.detail_en : item.detail_id }}
            </p>
            <p class="text-[10px] text-gray-400 mt-1 font-semibold">
              {{ $l('Executed by', 'Oleh') }}: {{ item.actor || '-' }}
            </p>
          </div>
        </div>
        </template>
      </div>
    </template>
  </div>
</template>
