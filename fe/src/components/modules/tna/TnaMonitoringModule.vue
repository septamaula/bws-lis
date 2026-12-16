<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue'
import * as XLSX from 'xlsx'
import {
  ArrowRightLeft,
  Award,
  BarChart3,
  BookOpen,
  Calendar,
  CheckCircle2,
  ChevronDown,
  ChevronRight,
  ChevronsDownUp,
  ChevronsUpDown,
  Clock,
  Compass,
  Download,
  ExternalLink,
  FileSpreadsheet,
  Filter,
  GraduationCap,
  History,
  Layers,
  Loader2,
  Presentation,
  Printer,
  RefreshCw,
  Search,
  Star,
  TrendingUp,
  Users,
  Wallet,
  X
} from 'lucide-vue-next'
import apiClient from '@/api/client'
import { useI18n } from '@/i18n'
import TablePagination from '@/components/TablePagination.vue'

const { l, locale } = useI18n()

const emit = defineEmits(['open-tna', 'open-program', 'open-class'])

// Master index state (for fast Pilih TNA selector + rolled-up metrics)
const loadingIndex = ref(true)
const errorMsg = ref('')
const rawTree = ref([])

// TNA Selector
const selectedTnaId = ref(null)

// Single-TNA full inheritance payload (cached per TNA id -> 0ms re-switch)
const drilldownCache = reactive(new Map())
const loadingDrill = ref(false)
const activeSection = ref('ALL') // 'ALL' | 'HIERARCHY' | 'BUDGET' | 'TRANSFERS' | 'EVALUATIONS' | 'PARTICIPANTS' | 'PAYMENTS' | 'TIMELINE'
const expandedPrograms = ref(new Set())
const ALL_SECTION_KEYS = ['ITEMS', 'TRANSFERS', 'HIERARCHY', 'BUDGET', 'EVALUATIONS', 'PARTICIPANTS', 'PAYMENTS', 'TIMELINE']
const collapsedSections = ref(new Set())
const collapsedRabPrograms = ref(new Set())
const programSearch = ref('')
const participantSearch = ref('')
const stageFilter = ref('ALL')

// Export state
const exportingExcel = ref(false)
const exportingPdf = ref(false)
const exportingCsv = ref(false)

function formatRupiah(val) {
  const n = Number(val || 0)
  return new Intl.NumberFormat('id-ID', {
    style: 'currency',
    currency: 'IDR',
    minimumFractionDigits: 0,
    maximumFractionDigits: 0
  }).format(n)
}

function formatVariance(val) {
  const n = Number(val || 0)
  if (n < 0) return `(${formatRupiah(Math.abs(n))})`
  return formatRupiah(n)
}

function formatScore(val) {
  if (val === null || val === undefined || val === '') return '-'
  const n = Number(val)
  return Number.isNaN(n) ? '-' : n.toFixed(1)
}

function formatRating(val) {
  if (val === null || val === undefined || val === '') return '-'
  const n = Number(val)
  return Number.isNaN(n) ? '-' : n.toFixed(2)
}

function formatDateTime(iso) {
  if (!iso) return '-'
  const d = new Date(iso)
  if (Number.isNaN(d.getTime())) return String(iso).slice(0, 16).replace('T', ' ')
  return new Intl.DateTimeFormat(locale.value === 'en' ? 'en-GB' : 'id-ID', {
    day: '2-digit',
    month: 'short',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit'
  }).format(d)
}

function stageBadgeMeta(stage) {
  switch (stage) {
    case 'TNA':
    case 'TNA_APPROVAL':
      return { label: l('TNA', 'TNA'), cls: 'bg-sky-50 text-[#0067AC] border-sky-200' }
    case 'BUDGET_TRANSFER':
      return { label: l('Budget Transfer', 'Transfer Anggaran'), cls: 'bg-purple-50 text-purple-700 border-purple-200' }
    case 'PROGRAM':
    case 'PROGRAM_APPROVAL':
      return { label: l('Program', 'Program'), cls: 'bg-indigo-50 text-indigo-700 border-indigo-200' }
    case 'CLASS':
      return { label: l('Class', 'Kelas'), cls: 'bg-emerald-50 text-emerald-700 border-emerald-200' }
    case 'FINANCE':
      return { label: l('Finance', 'Keuangan'), cls: 'bg-amber-50 text-amber-700 border-amber-200' }
    default:
      return { label: stage || '-', cls: 'bg-gray-100 text-gray-700 border-gray-200' }
  }
}

function statusBadgeClass(st) {
  const s = String(st || '').toUpperCase()
  if (['APPROVED', 'APPROVED_FINAL', 'DISBURSED', 'PAID', 'PASSED', 'COMPLETED', 'VERIFIED'].includes(s)) {
    return 'bg-emerald-50 text-emerald-700 border-emerald-200'
  }
  if (['PENDING_APPROVAL', 'PENDING_CHECKER', 'SUBMITTED', 'PENDING_LND', 'IN_PROGRESS', 'ONGOING', 'REVISED', 'REVISION'].includes(s)) {
    return 'bg-amber-50 text-amber-700 border-amber-200'
  }
  if (['REJECTED', 'FAILED', 'CANCELLED'].includes(s)) {
    return 'bg-rose-50 text-rose-700 border-rose-200'
  }
  if (['APPROVED_1', 'IN_PAYMENT_FORM', 'ENROLLED', 'REGISTERED'].includes(s)) {
    return 'bg-blue-50 text-[#0067AC] border-blue-200'
  }
  return 'bg-gray-100 text-gray-700 border-gray-200'
}

function formatStatusLabel(st) {
  if (!st) return '-'
  const s = String(st).toUpperCase().trim()
  const map = {
    NOT_STARTED: l('Not Started', 'Belum Dimulai'),
    ENROLLED: l('Enrolled', 'Terdaftar'),
    REGISTERED: l('Registered', 'Terdaftar'),
    IN_PROGRESS: l('In Progress', 'Sedang Berjalan'),
    ONGOING: l('Ongoing', 'Berlangsung'),
    COMPLETED: l('Completed', 'Selesai'),
    PASSED: l('Passed', 'Lulus'),
    FAILED: l('Failed', 'Tidak Lulus'),
    DRAFT: l('Draft', 'Draf'),
    SUBMITTED: l('Submitted', 'Diajukan'),
    PENDING_CHECKER: l('Pending Checker', 'Menunggu Pemeriksa'),
    PENDING_APPROVAL: l('Pending Approval', 'Menunggu Persetujuan'),
    PENDING_LND: l('Pending L&D Review', 'Menunggu Tinjauan L&D'),
    CHECKER_REVIEW: l('Checker Review', 'Tinjauan Pemeriksa'),
    APPROVER_REVIEW: l('Approver Review', 'Tinjauan Penyetuju'),
    APPROVED_1: l('Approved (Stage 1)', 'Disetujui (Tahap 1)'),
    APPROVED: l('Approved', 'Disetujui'),
    APPROVED_FINAL: l('Final Approved', 'Disetujui Final'),
    REVISED: l('Needs Revision', 'Perlu Revisi'),
    REVISION: l('Needs Revision', 'Perlu Revisi'),
    REJECTED: l('Rejected', 'Ditolak'),
    CANCELLED: l('Cancelled', 'Dibatalkan'),
    VERIFIED: l('Verified', 'Terverifikasi'),
    IN_PAYMENT_FORM: l('In Payment Form', 'Dalam Form Pembayaran'),
    DISBURSED: l('Disbursed', 'Dicairkan'),
    PAID: l('Paid', 'Dibayar')
  }
  if (map[s]) return map[s]
  return s
    .toLowerCase()
    .split('_')
    .map((w) => (w ? w[0].toUpperCase() + w.slice(1) : ''))
    .join(' ')
}

// Options available in Pilih TNA dropdown
const tnaOptions = computed(() => rawTree.value)

const selectedTnaNode = computed(() => {
  if (!selectedTnaId.value) return null
  return rawTree.value.find((t) => Number(t.id) === Number(selectedTnaId.value)) || null
})

const activeDrillData = computed(() => {
  if (!selectedTnaId.value) return null
  return drilldownCache.get(Number(selectedTnaId.value)) || null
})

// Filtered participants inside selected TNA
const filteredParticipants = computed(() => {
  const list = activeDrillData.value?.participants || []
  const q = participantSearch.value.trim().toLowerCase()
  if (!q) return list
  return list.filter((p) =>
    [p.nik, p.participant_name, p.department, p.class_code, p.batch_name, p.program_code, p.certificate_number]
      .some((f) => f && String(f).toLowerCase().includes(q))
  )
})

const filteredPrograms = computed(() => {
  const list = selectedTnaNode.value?.programs || []
  const q = programSearch.value.trim().toLowerCase()
  if (!q) return list

  return list
    .map((prog) => {
      const progMatches =
        String(prog.program_code || '').toLowerCase().includes(q)
        || String(prog.title || '').toLowerCase().includes(q)
        || String(prog.facilitator || '').toLowerCase().includes(q)
        || String(prog.department || '').toLowerCase().includes(q)

      if (progMatches) {
        return prog
      }

      const matchedClasses = (prog.classes || []).filter((cls) =>
        String(cls.class_code || '').toLowerCase().includes(q)
        || String(cls.batch_name || '').toLowerCase().includes(q)
        || String(cls.trainer_name || '').toLowerCase().includes(q)
        || String(cls.pic_display || cls.pic_name || '').toLowerCase().includes(q)
        || String(cls.method || '').toLowerCase().includes(q)
      )

      if (!matchedClasses.length) {
        return null
      }

      return { ...prog, classes: matchedClasses }
    })
    .filter(Boolean)
})

async function fetchIndexAndSelect(forceRefresh = false) {
  loadingIndex.value = true
  errorMsg.value = ''
  if (forceRefresh) {
    drilldownCache.clear()
  }
  try {
    const { data } = await apiClient.get('/tna/monitoring')
    rawTree.value = data.tree || []

    // Default to existing selectedTnaId if still in options, else pick smartest first TNA (with programs/classes, or latest)
    const opts = tnaOptions.value
    const stillExists = opts.some((t) => Number(t.id) === Number(selectedTnaId.value))
    if (!stillExists) {
      const preferred = opts.find((t) => (t.programs_count || 0) > 0) || opts[0] || null
      selectedTnaId.value = preferred ? preferred.id : null
    }

    if (selectedTnaId.value) {
      await loadSingleTnaInheritance(selectedTnaId.value, forceRefresh)
    }
  } catch (err) {
    errorMsg.value = err.response?.data?.message || l('Failed to load TNA list.', 'Gagal memuat daftar TNA.')
  } finally {
    loadingIndex.value = false
  }
}

async function loadSingleTnaInheritance(tnaId, force = false) {
  const id = Number(tnaId)
  if (!id) return

  // Auto-expand all programs under this selected 1 TNA
  const node = rawTree.value.find((t) => Number(t.id) === id)
  if (node?.programs?.length) {
    expandedPrograms.value = new Set(node.programs.map((p) => p.id))
  } else {
    expandedPrograms.value = new Set()
  }

  if (!force && drilldownCache.has(id)) {
    return
  }

  loadingDrill.value = true
  try {
    const { data } = await apiClient.get(`/tna/monitoring/${id}/drilldown`)
    drilldownCache.set(id, data)
  } catch (err) {
    errorMsg.value = err.response?.data?.message || l('Failed to load TNA inheritance detail.', 'Gagal memuat detail lengkap TNA.')
  } finally {
    loadingDrill.value = false
  }
}

watch(selectedTnaId, (newId) => {
  if (newId) {
    programSearch.value = ''
    participantSearch.value = ''
    resetAllTablePages()
    loadSingleTnaInheritance(newId)
  }
})

// Pagination state for all 6 tables in TNA Monitoring
const tnaItemsPage = ref(1)
const tnaItemsPerPage = ref(10)
const evalPage = ref(1)
const evalPerPage = ref(10)
const partPage = ref(1)
const partPerPage = ref(10)
const payPage = ref(1)
const payPerPage = ref(10)
const transferPage = ref(1)
const transferPerPage = ref(10)
const timelinePage = ref(1)
const timelinePerPage = ref(10)
const classPageMap = reactive({})
const classPerPageMap = reactive({})
const rabPageMap = reactive({})
const rabPerPageMap = reactive({})

function resetAllTablePages() {
  tnaItemsPage.value = 1
  evalPage.value = 1
  partPage.value = 1
  payPage.value = 1
  transferPage.value = 1
  timelinePage.value = 1
  Object.keys(classPageMap).forEach((k) => { classPageMap[k] = 1 })
  Object.keys(rabPageMap).forEach((k) => { rabPageMap[k] = 1 })
}

watch(participantSearch, () => {
  partPage.value = 1
})

watch(stageFilter, () => {
  timelinePage.value = 1
})

function paginateSlice(items, page, perPage) {
  const list = Array.isArray(items) ? items : []
  const size = Math.max(1, Number(perPage) || 10)
  const totalPages = Math.max(1, Math.ceil(list.length / size))
  const safePage = Math.min(Math.max(1, Number(page) || 1), totalPages)
  const start = (safePage - 1) * size
  return list.slice(start, start + size)
}

const paginatedTnaItems = computed(() =>
  paginateSlice(activeDrillData.value?.proposal?.items || [], tnaItemsPage.value, tnaItemsPerPage.value)
)
const paginatedEvalClasses = computed(() =>
  paginateSlice(activeDrillData.value?.classes || [], evalPage.value, evalPerPage.value)
)
const paginatedParticipants = computed(() =>
  paginateSlice(filteredParticipants.value, partPage.value, partPerPage.value)
)
const paymentDetailsList = computed(() => activeDrillData.value?.payment_details || [])
const paymentTransactionsList = computed(() =>
  !paymentDetailsList.value.length ? (activeDrillData.value?.transactions || []) : []
)
const paymentTotalCount = computed(() =>
  paymentDetailsList.value.length ? paymentDetailsList.value.length : paymentTransactionsList.value.length
)
const paginatedPaymentDetails = computed(() =>
  paginateSlice(paymentDetailsList.value, payPage.value, payPerPage.value)
)
const paginatedPaymentTransactions = computed(() =>
  paginateSlice(paymentTransactionsList.value, payPage.value, payPerPage.value)
)
const budgetTransfersList = computed(() => activeDrillData.value?.budget_transfers || [])
const totalBudgetTransferAmount = computed(() =>
  budgetTransfersList.value.reduce((acc, tr) => acc + Number(tr.transfer_amount || 0), 0)
)
const paginatedBudgetTransfers = computed(() =>
  paginateSlice(budgetTransfersList.value, transferPage.value, transferPerPage.value)
)
const milestonesList = computed(() => activeDrillData.value?.milestones || [])
const filteredMilestones = computed(() => {
  if (stageFilter.value === 'ALL') return milestonesList.value
  if (stageFilter.value === 'TNA') {
    return milestonesList.value.filter((m) => m.stage === 'TNA' || m.stage === 'TNA_APPROVAL')
  }
  if (stageFilter.value === 'PROGRAM') {
    return milestonesList.value.filter((m) => m.stage === 'PROGRAM' || m.stage === 'PROGRAM_APPROVAL')
  }
  return milestonesList.value.filter((m) => m.stage === stageFilter.value)
})
const paginatedMilestones = computed(() =>
  paginateSlice(filteredMilestones.value, timelinePage.value, timelinePerPage.value)
)

onMounted(() => {
  fetchIndexAndSelect()
})

function toggleProgram(programId) {
  const next = new Set(expandedPrograms.value)
  if (next.has(programId)) {
    next.delete(programId)
  } else {
    next.add(programId)
  }
  expandedPrograms.value = next
}

function isSectionOpen(key) {
  return !collapsedSections.value.has(key)
}

function toggleSection(key) {
  const next = new Set(collapsedSections.value)
  if (next.has(key)) {
    next.delete(key)
  } else {
    next.add(key)
  }
  collapsedSections.value = next
}

function isRabProgramOpen(programId) {
  return !collapsedRabPrograms.value.has(programId)
}

function toggleRabProgram(programId) {
  const next = new Set(collapsedRabPrograms.value)
  if (next.has(programId)) {
    next.delete(programId)
  } else {
    next.add(programId)
  }
  collapsedRabPrograms.value = next
}

function expandAllSections() {
  collapsedSections.value = new Set()
  collapsedRabPrograms.value = new Set()
  if (selectedTnaNode.value?.programs?.length) {
    expandedPrograms.value = new Set(selectedTnaNode.value.programs.map((p) => p.id))
  }
}

function collapseAllSections() {
  collapsedSections.value = new Set(ALL_SECTION_KEYS)
  collapsedRabPrograms.value = new Set((activeDrillData.value?.programs || []).map((p) => p.id))
  expandedPrograms.value = new Set()
}

// Export Multi-Sheet Excel (.xlsx) for the SELECTED 1 TNA
async function exportExcel() {
  if (!selectedTnaId.value) return
  exportingExcel.value = true
  try {
    const { data } = await apiClient.get('/tna/monitoring/export', {
      params: { tna_id: selectedTnaId.value }
    })
    const wb = XLSX.utils.book_new()
    const tree = data.tree || []
    const tna = tree[0] || selectedTnaNode.value || {}

    // Sheet 1: TNA Executive Summary
    const summaryRows = [
      ['BWS-LIS — SINGLE TNA MONITORING REPORT (FULL INHERITANCE)'],
      ['TNA Code', tna.proposal_code || '-'],
      ['Division / Dept', tna.department || '-'],
      ['Fiscal Year', tna.year || '-'],
      ['Status', formatStatusLabel(tna.status)],
      ['Generated At', new Date().toLocaleString('id-ID')],
      [],
      ['Indikator / Metric', 'Value'],
      ['TNA Items Count', tna.tna_items_count || 0],
      ['TNA Requested Budget (IDR)', Number(tna.total_budget_requested || 0)],
      ['TNA Approved Budget (IDR)', Number(tna.total_budget_approved || 0)],
      ['Total Program RAB Budget (IDR)', Number(tna.programs_budget_total || 0)],
      ['Total Realization (IDR)', Number(tna.realization_amount || 0)],
      ['Budget Variance / Remaining (IDR)', Number(tna.remaining_budget || 0)],
      ['Absorption (%)', `${tna.absorption_pct || 0}%`],
      ['Total Training Programs', tna.programs_count || 0],
      ['Total Class Batches', tna.classes_count || 0],
      ['Total Material Sessions', tna.sessions_count || 0],
      ['Enrolled Participants', tna.participants_count || 0],
      ['Participants Passed', tna.passed_count || 0],
      ['Certificates Issued', tna.certificates_count || 0],
      ['Avg Pre-Test Score', tna.avg_pre_test ?? '-'],
      ['Avg Post-Test Score', tna.avg_post_test ?? '-'],
      ['Avg Final Score', tna.avg_final_score ?? '-'],
      ['Class Evaluation Respondents', tna.eval_count || 0],
      ['Avg Evaluation Rating (1-5)', tna.avg_eval_overall ?? '-']
    ]
    XLSX.utils.book_append_sheet(wb, XLSX.utils.aoa_to_sheet(summaryRows), '1. Ringkasan TNA')

    // Sheet 2: TNA Items
    const itemRows = (activeDrillData.value?.proposal?.items || []).map((it, idx) => ({
      '#': idx + 1,
      'Training Need / Program Recommendation': it.recommended_program || '-',
      'Category': it.category?.name || it.category_name || '-',
      'Sub Category': it.sub_category?.name || it.sub_category_name || '-',
      'Target Participants': it.target_participants_count || 0,
      'Quarter': it.execution_quarter || '-',
      'Estimated Budget (IDR)': Number(it.budget || it.estimated_cost || 0),
      'Realization (IDR)': Number(it.realization_amount || 0)
    }))
    XLSX.utils.book_append_sheet(wb, XLSX.utils.json_to_sheet(itemRows.length ? itemRows : [{ Info: 'No TNA items' }]), '2. Item TNA')

    // Sheet 3: Programs & Budget RAB
    const progRows = (tna.programs || []).map((p) => ({
      'TNA Code': tna.proposal_code,
      'Program Code': p.program_code,
      'Program Title': p.title,
      'Execution Type': p.execution_type,
      'Category': p.category || '-',
      'Facilitator / Vendor': p.facilitator || '-',
      'Start Date': p.start_date || '-',
      'End Date': p.end_date || '-',
      'Status': formatStatusLabel(p.status),
      'Classes': p.classes_count,
      'Participants': p.participants_count,
      'Passed': p.passed_count,
      'Certificates': p.certificates_count,
      'Total RAB (IDR)': Number(p.total_budget || 0),
      'Company/Vendor RAB (IDR)': Number(p.bulky_budget || 0),
      'Employee Reimburse RAB (IDR)': Number(p.employee_budget || 0),
      'Realization (IDR)': Number(p.realization_amount || 0),
      'Variance (IDR)': Number(p.remaining_budget || 0),
      'Absorption (%)': `${p.absorption_pct || 0}%`,
      'Avg Final Score': p.avg_final_score ?? '-',
      'Avg Eval Rating': p.avg_eval_overall ?? '-'
    }))
    XLSX.utils.book_append_sheet(wb, XLSX.utils.json_to_sheet(progRows.length ? progRows : [{ Info: 'No programs' }]), '3. Program & RAB')

    // Sheet 4: Classes & Eval
    const clsRows = []
    ;(tna.programs || []).forEach((p) => {
      ;(p.classes || []).forEach((c) => {
        clsRows.push({
          'Program Code': p.program_code,
          'Program Title': p.title,
          'Class Code': c.class_code,
          'Batch Name': c.batch_name,
          'Method': c.method,
          'Trainer': c.trainer_name || '-',
          'Person in Charge': c.pic_display || c.pic_name || '-',
          'Start Date': c.start_date || '-',
          'End Date': c.end_date || '-',
          'Status': formatStatusLabel(c.dual_control_status),
          'Sessions': c.sessions_count,
          'Participants': c.participants_count,
          'Passed': c.passed_count,
          'Certificates': c.certificates_count,
          'Attendance (%)': c.avg_attendance ?? '-',
          'Pre-Test': c.avg_pre_test ?? '-',
          'Post-Test': c.avg_post_test ?? '-',
          'Final Score': c.avg_final_score ?? '-',
          'Eval Respondents': c.eval_count,
          'Eval Overall (1-5)': c.avg_eval_overall ?? '-',
          'Eval Instructor': c.avg_eval_instructor ?? '-',
          'Eval Material': c.avg_eval_material ?? '-',
          'Eval Committee': c.avg_eval_committee ?? '-',
          'Realization (IDR)': Number(c.realized_amount || 0)
        })
      })
    })
    XLSX.utils.book_append_sheet(wb, XLSX.utils.json_to_sheet(clsRows.length ? clsRows : [{ Info: 'No classes' }]), '4. Kelas & Evaluasi')

    // Sheet 5: Evaluations Detail
    const evalRows = (data.evaluations || []).map((ev) => ({
      'Program Code': ev.program_code,
      'Class Code': ev.class_code,
      'Batch Name': ev.batch_name,
      'NIK': ev.nik,
      'Participant Name': ev.participant_name,
      'Instructor Score': ev.instructor_score ?? '-',
      'Material Score': ev.material_score ?? '-',
      'Committee Score': ev.committee_score ?? '-',
      'Overall Rating': ev.overall_score ?? '-',
      'Feedback': ev.feedback_notes || '-',
      'Submitted At': ev.submitted_at || '-'
    }))
    XLSX.utils.book_append_sheet(wb, XLSX.utils.json_to_sheet(evalRows.length ? evalRows : [{ Info: 'No evaluation responses' }]), '5. Detail Evaluasi')

    // Sheet 6: Participants & Certificates
    const partRows = (data.participants || []).map((p) => ({
      'Program Code': p.program_code,
      'Program Title': p.program_title,
      'Class Code': p.class_code,
      'Batch Name': p.batch_name,
      'NIK': p.nik,
      'Participant Name': p.participant_name,
      'Division / Dept': p.department || '-',
      'Placement / Branch': p.branch || '-',
      'Position': p.position || '-',
      'Attendance (%)': p.attendance_percentage ?? '-',
      'Pre-Test': p.pre_test_score ?? '-',
      'Post-Test': p.post_test_score ?? '-',
      'Task Score': p.task_score ?? '-',
      'Final Score': p.final_score ?? '-',
      'Grade': p.grade || '-',
      'Completion Status': formatStatusLabel(p.completion_status || 'ENROLLED'),
      'Certificate Number': p.certificate_number || '-',
      'Certificate Issued Date': p.certificate_issued_at || '-'
    }))
    XLSX.utils.book_append_sheet(wb, XLSX.utils.json_to_sheet(partRows.length ? partRows : [{ Info: 'No participants' }]), '6. Peserta & Sertifikat')

    // Sheet 7: Financial Realizations
    const payRows = (data.payments || []).map((pd) => ({
      'Detail / TRX No': pd.detail_number,
      'Realization Form No': pd.form_number,
      'Form Status': pd.form_status,
      'Validation Status': formatStatusLabel(pd.validation_status),
      'Program Code': pd.program_code,
      'Program Name': pd.program_name,
      'Class Code': pd.cls_code || '-',
      'Category': pd.category,
      'Payee Type': pd.payee_type,
      'PIC Name': pd.pic_name || '-',
      'NIK / Acc No': pd.nik_or_acc_no || '-',
      'Account Name': pd.acc_name || '-',
      'Gross Amount (IDR)': Number(pd.amount || 0),
      'Net Transfer (IDR)': Number(pd.total_transfer || 0),
      'Date': pd.transaction_date || '-'
    }))
    XLSX.utils.book_append_sheet(wb, XLSX.utils.json_to_sheet(payRows.length ? payRows : [{ Info: 'No payments' }]), '7. Realisasi Pembayaran')

    // Sheet 8: Budget Transfers
    const transferRows = (data.budget_transfers || activeDrillData.value?.budget_transfers || []).map((tr) => ({
      'Transfer Code': tr.transfer_code,
      'Date': tr.transferred_at || (tr.created_at ? String(tr.created_at).slice(0, 16).replace('T', ' ') : '-'),
      'Source Program': tr.source_program_name || '-',
      'Destination Program': tr.destination_program_name || '-',
      'Transfer Amount (IDR)': Number(tr.transfer_amount || 0),
      'Reason / Notes': tr.reason || '-',
      'Memo Document': tr.memo_document_name || '-',
      'Transferred By': tr.transferred_by_name || tr.transferred_by?.name || '-',
      'Approved By': tr.approved_by_name || tr.approved_by?.name || '-',
      'Status': formatStatusLabel(tr.status)
    }))
    XLSX.utils.book_append_sheet(wb, XLSX.utils.json_to_sheet(transferRows.length ? transferRows : [{ Info: 'No budget transfers' }]), '8. Transfer Anggaran')

    // Sheet 9: Chronological Activity Timeline
    const timelineRows = (activeDrillData.value?.milestones || []).map((m, idx) => ({
      No: idx + 1,
      [l('Timestamp', 'Waktu')]: formatDateTime(m.timestamp),
      [l('Stage', 'Tahapan')]: stageBadgeMeta(m.stage).label,
      [l('Code', 'Kode')]: m.code || '-',
      [l('Activity', 'Aktivitas')]: locale.value === 'en' ? m.title_en : m.title_id,
      [l('Detail', 'Rincian')]: locale.value === 'en' ? m.detail_en : m.detail_id,
      [l('Executed By', 'Pelaksana')]: m.actor || '-',
      [l('Status', 'Status')]: formatStatusLabel(m.status)
    }))
    XLSX.utils.book_append_sheet(
      wb,
      XLSX.utils.json_to_sheet(timelineRows.length ? timelineRows : [{ Info: l('No activity recorded', 'Belum ada aktivitas tercatat') }]),
      l('9. Activity Timeline', '9. Riwayat Aktivitas')
    )

    const code = tna.proposal_code || `TNA-${selectedTnaId.value}`
    XLSX.writeFile(wb, `BWS_Monitoring_${code}_${new Date().toISOString().slice(0, 10)}.xlsx`)
  } catch (err) {
    errorMsg.value = err.response?.data?.message || l('Failed to export Excel report.', 'Gagal mengekspor laporan Excel.')
  } finally {
    exportingExcel.value = false
  }
}

function escHtml(v) {
  return String(v ?? '')
    .replaceAll('&', '&amp;')
    .replaceAll('<', '&lt;')
    .replaceAll('>', '&gt;')
    .replaceAll('"', '&quot;')
}

// Export PDF (A4 Landscape Full 1-TNA Inheritance)
async function exportPdf() {
  if (!selectedTnaId.value) return
  exportingPdf.value = true
  try {
    const { data } = await apiClient.get('/tna/monitoring/export', {
      params: { tna_id: selectedTnaId.value }
    })
    const tree = data.tree || []
    const tna = tree[0] || selectedTnaNode.value || {}
    const participants = data.participants || []
    const evaluations = data.evaluations || []
    const payments = data.payments || []
    const tnaItems = activeDrillData.value?.proposal?.items || []

    let progHtml = ''
    ;(tna.programs || []).forEach((p) => {
      let clsHtml = ''
      ;(p.classes || []).forEach((c) => {
        clsHtml += `
          <tr class="cls-row">
            <td style="padding-left:26px;">&#8627; <strong>${escHtml(c.class_code)}</strong> — ${escHtml(c.batch_name)}</td>
            <td>${escHtml(c.method || '-')} | ${escHtml(c.trainer_name || '-')}<br/><span style="color:#64748b">${escHtml(l('Person in Charge', 'Penanggung Jawab'))}: ${escHtml(c.pic_display || c.pic_name || '-')}</span></td>
            <td>${c.start_date || '-'} s/d ${c.end_date || '-'} (${c.sessions_count} sesi)</td>
            <td class="num">${c.participants_count} (${c.passed_count})</td>
            <td class="num">${formatScore(c.avg_pre_test)} &rarr; ${formatScore(c.avg_post_test)} (Fin: <strong>${formatScore(c.avg_final_score)}</strong>)</td>
            <td class="num">${c.avg_eval_overall ? `${formatRating(c.avg_eval_overall)}★ (${c.eval_count})` : '-'}</td>
            <td class="num"><strong>${c.certificates_count}</strong></td>
            <td class="num">-</td>
            <td class="num">${formatRupiah(c.realized_amount)}</td>
          </tr>
        `
      })
      progHtml += `
        <tr class="prog-row">
          <td><strong>${escHtml(p.program_code)}</strong> — ${escHtml(p.title)} <span class="badge">${escHtml(p.execution_type)}</span></td>
          <td>${escHtml(p.category || '-')}</td>
          <td>${p.classes_count} ${l('Classes', 'Kelas')}</td>
          <td class="num">${p.participants_count} (${p.passed_count})</td>
          <td class="num">${formatScore(p.avg_final_score)}</td>
          <td class="num">${p.avg_eval_overall ? `${formatRating(p.avg_eval_overall)}★` : '-'}</td>
          <td class="num"><strong>${p.certificates_count}</strong></td>
          <td class="num"><strong>${formatRupiah(p.total_budget)}</strong></td>
          <td class="num"><strong>${formatRupiah(p.realization_amount)}</strong> (${p.absorption_pct}%)</td>
        </tr>
        ${clsHtml}
      `
    })

    const itemsRowsHtml = tnaItems.map((it, idx) => `
      <tr>
        <td class="num">${idx + 1}</td>
        <td><strong>${escHtml(it.recommended_program || '-')}</strong></td>
        <td>${escHtml(it.category?.name || it.category_name || '-')}</td>
        <td class="num">${it.target_participants_count || 0}</td>
        <td class="num">${formatRupiah(it.budget || it.estimated_cost || 0)}</td>
        <td class="num">${formatRupiah(it.realization_amount || 0)}</td>
      </tr>
    `).join('')

    const partRowsHtml = participants.map((p, idx) => `
      <tr>
        <td class="num">${idx + 1}</td>
        <td>${escHtml(p.program_code)} / ${escHtml(p.class_code)}</td>
        <td>${escHtml(p.nik)}</td>
        <td><strong>${escHtml(p.participant_name)}</strong></td>
        <td>${escHtml(p.department || '-')}</td>
        <td class="num">${p.attendance_percentage ?? '-'}%</td>
        <td class="num">${formatScore(p.pre_test_score)} / ${formatScore(p.post_test_score)} / <strong>${formatScore(p.final_score)}</strong></td>
        <td>${escHtml(formatStatusLabel(p.completion_status || 'ENROLLED'))}</td>
        <td><strong>${escHtml(p.certificate_number || '-')}</strong></td>
        <td>${escHtml(p.certificate_issued_at || '-')}</td>
      </tr>
    `).join('')

    const evalRowsHtml = evaluations.map((ev, idx) => `
      <tr>
        <td class="num">${idx + 1}</td>
        <td>${escHtml(ev.class_code)} — ${escHtml(ev.batch_name)}</td>
        <td>${escHtml(ev.participant_name)} (${escHtml(ev.nik)})</td>
        <td class="num">${formatRating(ev.instructor_score)}</td>
        <td class="num">${formatRating(ev.material_score)}</td>
        <td class="num">${formatRating(ev.committee_score)}</td>
        <td class="num"><strong>${formatRating(ev.overall_score)}★</strong></td>
        <td>${escHtml(ev.feedback_notes || '-')}</td>
      </tr>
    `).join('')

    const payRowsHtml = payments.map((pd, idx) => `
      <tr>
        <td class="num">${idx + 1}</td>
        <td>${escHtml(pd.detail_number)}</td>
        <td>${escHtml(pd.form_number)}</td>
        <td>${escHtml(pd.program_code)} ${pd.cls_code ? `/ ${escHtml(pd.cls_code)}` : ''}</td>
        <td>${escHtml(pd.category)} (${escHtml(pd.payee_type)})</td>
        <td>${escHtml(pd.acc_name || pd.pic_name || '-')}</td>
        <td>${escHtml(formatStatusLabel(pd.validation_status))}</td>
        <td class="num"><strong>${formatRupiah(pd.total_transfer)}</strong></td>
      </tr>
    `).join('')

    const transfers = data.budget_transfers || activeDrillData.value?.budget_transfers || []
    const transferRowsHtml = transfers.map((tr, idx) => `
      <tr>
        <td class="num">${idx + 1}</td>
        <td><strong>${escHtml(tr.transfer_code)}</strong><br/><span style="color:#64748b">${escHtml(tr.transferred_at || '-')}</span></td>
        <td>${escHtml(tr.source_program_name || '-')} &rarr; <strong>${escHtml(tr.destination_program_name || '-')}</strong></td>
        <td>${escHtml(tr.reason || '-')}${tr.memo_document_name ? `<br/><span style="color:#0067AC">${escHtml(tr.memo_document_name)}</span>` : ''}</td>
        <td>${escHtml(tr.transferred_by_name || tr.transferred_by?.name || '-')}</td>
        <td>${escHtml(formatStatusLabel(tr.status))}</td>
        <td class="num"><strong>${formatRupiah(tr.transfer_amount)}</strong></td>
      </tr>
    `).join('')

    const html = `<!DOCTYPE html>
<html>
<head>
  <meta charset="utf-8" />
  <title>BWS-LIS TNA Report - ${escHtml(tna.proposal_code)}</title>
  <style>
    @page { size: A4 landscape; margin: 12mm; }
    * { box-sizing: border-box; }
    body { font-family: 'Segoe UI', Arial, sans-serif; color: #0f172a; margin: 0; font-size: 9.5px; line-height: 1.4; }
    .header { display: flex; justify-content: space-between; align-items: flex-end; border-bottom: 3px solid #0067AC; padding-bottom: 8px; margin-bottom: 12px; }
    .brand { font-size: 16px; font-weight: 800; color: #002855; }
    .sub { font-size: 10px; color: #475569; margin-top: 2px; }
    .meta { text-align: right; font-size: 9px; color: #475569; }
    .kpi-grid { display: grid; grid-template-columns: repeat(6, 1fr); gap: 8px; margin-bottom: 14px; }
    .kpi { border: 1px solid #cbd5e1; border-radius: 8px; padding: 8px; background: #f8fafc; }
    .kpi-label { font-size: 8px; text-transform: uppercase; font-weight: 700; color: #64748b; }
    .kpi-val { font-size: 12.5px; font-weight: 800; color: #002855; margin-top: 2px; }
    .kpi-sub { font-size: 8px; color: #475569; margin-top: 2px; }
    .section-title { font-size: 11.5px; font-weight: 800; color: #002855; margin: 14px 0 6px; padding-left: 8px; border-left: 4px solid #0067AC; }
    table { width: 100%; border-collapse: collapse; font-size: 9px; margin-bottom: 10px; }
    th, td { border: 1px solid #cbd5e1; padding: 4px 6px; text-align: left; }
    th { background: #e8f1fa; font-weight: 700; color: #002855; font-size: 8.5px; text-transform: uppercase; }
    .num { text-align: right; font-variant-numeric: tabular-nums; }
    .prog-row { background: #f8fafc; }
    .badge { background: #e2e8f0; border-radius: 4px; padding: 1px 4px; font-size: 8px; font-weight: 700; }
    .page-break { page-break-before: always; }
  </style>
</head>
<body>
  <div class="header">
    <div>
      <div class="brand">BANK WOORI SAUDARA — MONITORING TNA: ${escHtml(tna.proposal_code)}</div>
      <div class="sub">FY ${tna.year} &bull; Proposer: ${escHtml(tna.proposer_name)} &bull; Status: ${escHtml(formatStatusLabel(tna.status))}</div>
    </div>
    <div class="meta">
      <div>${l('Printed:', 'Dicetak:')} ${new Date().toLocaleString('id-ID')}</div>
      <div>Learning Integrated System (BWS-LIS)</div>
    </div>
  </div>

  <div class="kpi-grid">
    <div class="kpi"><div class="kpi-label">TNA Approved</div><div class="kpi-val">${formatRupiah(tna.total_budget_approved || tna.total_budget_requested)}</div><div class="kpi-sub">${tna.tna_items_count} TNA Items</div></div>
    <div class="kpi"><div class="kpi-label">Programs & Classes</div><div class="kpi-val">${tna.programs_count} Prog / ${tna.classes_count} Cls</div><div class="kpi-sub">${tna.sessions_count} Sessions</div></div>
    <div class="kpi"><div class="kpi-label">Program RAB Total</div><div class="kpi-val">${formatRupiah(tna.programs_budget_total)}</div><div class="kpi-sub">Allocated</div></div>
    <div class="kpi"><div class="kpi-label">Total Realization</div><div class="kpi-val">${formatRupiah(tna.realization_amount)}</div><div class="kpi-sub">${tna.absorption_pct}% Absorption</div></div>
    <div class="kpi"><div class="kpi-label">Score & Eval</div><div class="kpi-val">${formatScore(tna.avg_final_score)} / ${formatRating(tna.avg_eval_overall)}★</div><div class="kpi-sub">${tna.eval_count} Evals</div></div>
    <div class="kpi"><div class="kpi-label">Certificates</div><div class="kpi-val">${tna.certificates_count} / ${tna.participants_count}</div><div class="kpi-sub">${tna.passed_count} Passed</div></div>
  </div>

  <div class="section-title">1. TNA Line Items (${tnaItems.length})</div>
  <table>
    <thead><tr><th class="num">#</th><th>Training Need</th><th>Category</th><th class="num">Target Pax</th><th class="num">Budget</th><th class="num">Realization</th></tr></thead>
    <tbody>${itemsRowsHtml || '<tr><td colspan="6" style="text-align:center;">No TNA items.</td></tr>'}</tbody>
  </table>

  <div class="section-title">2. Training Programs & Class Batches Inheritance</div>
  <table>
    <thead>
      <tr>
        <th>Program / Class Batch</th><th>Category / Method</th><th>Schedule / Batches</th>
        <th class="num">Pax (Pass)</th><th class="num">Scores (Pre/Post/Fin)</th>
        <th class="num">Eval</th><th class="num">Certs</th><th class="num">Program RAB</th><th class="num">Realization</th>
      </tr>
    </thead>
    <tbody>${progHtml || '<tr><td colspan="9" style="text-align:center;">No programs yet.</td></tr>'}</tbody>
  </table>

  <div class="page-break"></div>
  <div class="section-title">3. Participants, Scores & Certificates Issued (${participants.length})</div>
  <table>
    <thead><tr><th class="num">#</th><th>Program / Class</th><th>NIK</th><th>Name</th><th>Dept</th><th class="num">Attend</th><th class="num">Pre/Post/Fin</th><th>Status</th><th>Certificate No</th><th>Issued Date</th></tr></thead>
    <tbody>${partRowsHtml || '<tr><td colspan="10" style="text-align:center;">No participants.</td></tr>'}</tbody>
  </table>

  <div class="section-title">4. Class Evaluations (${evaluations.length})</div>
  <table>
    <thead><tr><th class="num">#</th><th>Class</th><th>Participant</th><th class="num">Instr</th><th class="num">Mat</th><th class="num">Comm</th><th class="num">Overall</th><th>Feedback</th></tr></thead>
    <tbody>${evalRowsHtml || '<tr><td colspan="8" style="text-align:center;">No evaluations.</td></tr>'}</tbody>
  </table>

  <div class="section-title">5. Payment Realizations (${payments.length})</div>
  <table>
    <thead><tr><th class="num">#</th><th>Detail / TRX No</th><th>Form No</th><th>Program / Class</th><th>Category</th><th>Payee</th><th>Status</th><th class="num">Transfer</th></tr></thead>
    <tbody>${payRowsHtml || '<tr><td colspan="8" style="text-align:center;">No payment realizations.</td></tr>'}</tbody>
  </table>

  <div class="section-title">6. Budget Transfers (${transfers.length})</div>
  <table>
    <thead><tr><th class="num">#</th><th>Transfer Code</th><th>Source &rarr; Destination Program</th><th>Reason / Memo</th><th>Actor</th><th>Status</th><th class="num">Amount</th></tr></thead>
    <tbody>${transferRowsHtml || '<tr><td colspan="7" style="text-align:center;">No budget transfers recorded.</td></tr>'}</tbody>
  </table>
</body>
</html>`

    const iframe = document.createElement('iframe')
    iframe.style.position = 'fixed'
    iframe.style.width = '0'
    iframe.style.height = '0'
    iframe.style.border = '0'
    document.body.appendChild(iframe)

    const doc = iframe.contentWindow.document
    doc.open()
    doc.write(html)
    doc.close()

    iframe.contentWindow.focus()
    setTimeout(() => {
      iframe.contentWindow.print()
      setTimeout(() => {
        if (iframe.parentNode) iframe.parentNode.removeChild(iframe)
      }, 1500)
    }, 250)
  } catch (err) {
    errorMsg.value = err.response?.data?.message || l('Failed to prepare PDF report.', 'Gagal menyiapkan laporan PDF.')
  } finally {
    exportingPdf.value = false
  }
}

async function exportCsv() {
  if (!selectedTnaId.value) return
  exportingCsv.value = true
  try {
    const { data } = await apiClient.get('/tna/monitoring/export', {
      params: { tna_id: selectedTnaId.value }
    })
    const tree = data.tree || []
    const tna = tree[0] || selectedTnaNode.value || {}
    const transfers = data.budget_transfers || activeDrillData.value?.budget_transfers || []
    const participants = data.participants || []
    const payments = data.payments || []
    const milestones = activeDrillData.value?.milestones || []

    const rows = []
    rows.push({
      stage: l('TNA Document', 'Dokumen TNA'),
      code: tna.proposal_code || '-',
      parent: '-',
      name: tna.department || 'Bank Wide',
      actor: tna.proposer_name || '-',
      schedule: `FY ${tna.year || '-'}`,
      budget: Number(tna.total_budget_approved || tna.total_budget_requested || 0),
      realization: Number(tna.realization_amount || 0),
      status: formatStatusLabel(tna.status),
      notes: `${tna.programs_count || 0} program, ${tna.classes_count || 0} kelas`
    })

    transfers.forEach((tr) => {
      rows.push({
        stage: l('Budget Transfer', 'Transfer Anggaran'),
        code: tr.transfer_code || '-',
        parent: tna.proposal_code || '-',
        name: `${tr.source_program_name || '-'} -> ${tr.destination_program_name || '-'}`,
        actor: tr.transferred_by_name || tr.transferred_by?.name || '-',
        schedule: tr.transferred_at ? String(tr.transferred_at).slice(0, 16).replace('T', ' ') : '-',
        budget: Number(tr.transfer_amount || 0),
        realization: 0,
        status: formatStatusLabel(tr.status),
        notes: tr.reason || '-'
      })
    })

    ;(tna.programs || []).forEach((p) => {
      rows.push({
        stage: l('Work Program', 'Program Kerja'),
        code: p.program_code || '-',
        parent: tna.proposal_code || '-',
        name: p.title || '-',
        actor: p.facilitator || '-',
        schedule: `${p.start_date || '-'} s/d ${p.end_date || '-'}`,
        budget: Number(p.total_budget || 0),
        realization: Number(p.realized_amount || 0),
        status: formatStatusLabel(p.status),
        notes: `${p.classes_count || 0} kelas, ${p.participants_count || 0} peserta`
      })

      ;(p.classes || []).forEach((c) => {
        rows.push({
          stage: l('Class Batch', 'Kelas'),
          code: c.class_code || '-',
          parent: p.program_code || '-',
          name: c.batch_name || '-',
          actor: c.pic_display || c.pic_name || c.trainer_name || '-',
          schedule: `${c.start_date || '-'} s/d ${c.end_date || '-'}`,
          budget: 0,
          realization: Number(c.realized_amount || 0),
          status: formatStatusLabel(c.dual_control_status),
          notes: `${c.method || '-'} | ${c.participants_count || 0} peserta, ${c.certificates_count || 0} sertifikat`
        })
      })
    })

    participants.forEach((pt) => {
      rows.push({
        stage: l('Participant', 'Peserta'),
        code: pt.nik || '-',
        parent: pt.class_code || '-',
        name: pt.participant_name || '-',
        actor: pt.department || '-',
        schedule: pt.certificate_issued_at || '-',
        budget: 0,
        realization: pt.final_score !== null && pt.final_score !== undefined ? Number(pt.final_score) : '-',
        status: formatStatusLabel(pt.completion_status || 'ENROLLED'),
        notes: pt.certificate_number ? `${l('Cert', 'Sertifikat')}: ${pt.certificate_number}` : '-'
      })
    })

    payments.forEach((pd) => {
      rows.push({
        stage: l('Payment', 'Pembayaran'),
        code: pd.detail_number || '-',
        parent: pd.cls_code || pd.program_code || '-',
        name: `${pd.category || '-'} — ${pd.acc_name || pd.pic_name || '-'}`,
        actor: pd.pic_name || '-',
        schedule: pd.transaction_date || '-',
        budget: Number(pd.amount || 0),
        realization: Number(pd.total_transfer || 0),
        status: formatStatusLabel(pd.validation_status),
        notes: pd.form_number ? `Form: ${pd.form_number}` : '-'
      })
    })

    milestones.forEach((m) => {
      rows.push({
        stage: stageBadgeMeta(m.stage).label,
        code: m.code || '-',
        parent: tna.proposal_code || '-',
        name: locale.value === 'en' ? m.title_en : m.title_id,
        actor: m.actor || '-',
        schedule: formatDateTime(m.timestamp),
        budget: '-',
        realization: '-',
        status: formatStatusLabel(m.status),
        notes: locale.value === 'en' ? m.detail_en : m.detail_id
      })
    })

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
    const escCsv = (val) => `"${String(val ?? '').replaceAll('"', '""')}"`
    const lines = [
      headers.map(escCsv).join(','),
      ...rows.map((r) =>
        [r.stage, r.code, r.parent, r.name, r.actor, r.schedule, r.budget, r.realization, r.status, r.notes]
          .map(escCsv)
          .join(',')
      )
    ]

    const blob = new Blob(['\uFEFF' + lines.join('\r\n')], { type: 'text/csv;charset=utf-8;' })
    const url = URL.createObjectURL(blob)
    const a = document.createElement('a')
    const code = tna.proposal_code || `TNA-${selectedTnaId.value}`
    a.href = url
    a.download = `BWS_Monitoring_${code}_${new Date().toISOString().slice(0, 10)}.csv`
    document.body.appendChild(a)
    a.click()
    setTimeout(() => {
      document.body.removeChild(a)
      URL.revokeObjectURL(url)
    }, 150)
  } catch (err) {
    errorMsg.value = err.response?.data?.message || l('Failed to export CSV report.', 'Gagal mengekspor laporan CSV.')
  } finally {
    exportingCsv.value = false
  }
}
</script>

<template>
  <div class="flex flex-col gap-5">
    <!-- HEADER + PROMINENT PILIH TNA SELECTOR + EXPORT BUTTONS -->
    <div class="bg-linear-to-r from-[#002855] via-[#004e92] to-[#0067AC] rounded-3xl p-6 text-white shadow-md relative overflow-hidden">
      <div class="absolute right-0 top-0 w-72 h-72 bg-white/5 rounded-full -translate-y-1/2 translate-x-1/3 pointer-events-none"></div>
      <div class="relative z-10 flex flex-col gap-4">
        <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-4">
          <div>
            <div class="flex items-center gap-2 text-blue-200 text-[11px] font-bold uppercase tracking-wider mb-1">
              <Compass class="w-4 h-4" />
              <span>{{ $l('Integrated TNA Execution Overview', 'Ringkasan Pelaksanaan TNA Terpadu') }}</span>
            </div>
            <h2 class="text-2xl font-extrabold tracking-tight">
              {{ $l('TNA Monitoring', 'Pemantauan TNA') }}
            </h2>
            <p class="text-xs text-blue-100 mt-1 max-w-2xl">
              {{ $l(
                'Select a TNA document to monitor all linked work programs, classes, budget realizations, evaluations, participant scores, and issued certificates.',
                'Pilih dokumen TNA untuk memantau seluruh program kerja, kelas pelatihan, realisasi anggaran, evaluasi, nilai peserta, hingga sertifikat terbit.'
              ) }}
            </p>
          </div>

          <div class="flex flex-wrap items-center gap-2 shrink-0">
            <button
              type="button"
              @click="fetchIndexAndSelect(true)"
              :disabled="loadingIndex || loadingDrill"
              class="px-3.5 py-2.5 rounded-full bg-white/15 hover:bg-white/25 text-white font-bold text-xs flex items-center gap-1.5 transition cursor-pointer disabled:opacity-50"
            >
              <RefreshCw class="w-3.5 h-3.5" :class="{ 'animate-spin': loadingIndex || loadingDrill }" />
              <span>{{ $l('Refresh', 'Muat Ulang') }}</span>
            </button>

            <button
              type="button"
              @click="exportCsv"
              :disabled="exportingCsv || !selectedTnaId"
              class="px-4 py-2.5 rounded-full bg-white/15 hover:bg-white/25 text-white font-extrabold text-xs shadow-sm flex items-center gap-1.5 transition cursor-pointer disabled:opacity-50 border border-white/25"
            >
              <Loader2 v-if="exportingCsv" class="w-3.5 h-3.5 animate-spin" />
              <Download v-else class="w-3.5 h-3.5" />
              <span>{{ exportingCsv ? $l('Exporting...', 'Mengekspor...') : $l('Export CSV', 'Ekspor CSV') }}</span>
            </button>

            <button
              type="button"
              @click="exportExcel"
              :disabled="exportingExcel || !selectedTnaId"
              class="px-4 py-2.5 rounded-full bg-emerald-500 hover:bg-emerald-600 text-white font-extrabold text-xs shadow-sm flex items-center gap-1.5 transition cursor-pointer disabled:opacity-50"
            >
              <Loader2 v-if="exportingExcel" class="w-3.5 h-3.5 animate-spin" />
              <FileSpreadsheet v-else class="w-3.5 h-3.5" />
              <span>{{ exportingExcel ? $l('Exporting...', 'Mengekspor...') : $l('Export Excel (.xlsx)', 'Ekspor Excel (.xlsx)') }}</span>
            </button>

            <button
              type="button"
              @click="exportPdf"
              :disabled="exportingPdf || !selectedTnaId"
              class="px-4 py-2.5 rounded-full bg-white text-[#002855] hover:bg-blue-50 font-extrabold text-xs shadow-sm flex items-center gap-1.5 transition cursor-pointer disabled:opacity-50"
            >
              <Loader2 v-if="exportingPdf" class="w-3.5 h-3.5 animate-spin" />
              <Printer v-else class="w-3.5 h-3.5 text-rose-600" />
              <span>{{ exportingPdf ? $l('Preparing PDF...', 'Menyiapkan PDF...') : $l('Export PDF', 'Ekspor PDF') }}</span>
            </button>
          </div>
        </div>

        <!-- PROMINENT SELECT TNA PICKER BAR -->
        <div class="bg-white/12 backdrop-blur-xs border border-white/20 rounded-2xl p-3 flex flex-wrap items-center gap-3">
          <div class="flex items-center gap-2 shrink-0 text-xs font-extrabold text-blue-100">
            <Compass class="w-4 h-4 text-emerald-300" />
            <span>{{ $l('Select TNA:', 'Pilih TNA:') }}</span>
          </div>

          <select
            v-model="selectedTnaId"
            class="flex-1 min-w-[260px] bg-white text-[#002855] font-extrabold text-xs rounded-xl px-3.5 py-2.5 border border-white focus:outline-none shadow-xs cursor-pointer"
          >
            <option v-if="tnaOptions.length === 0" :value="null">
              {{ loadingIndex ? $l('Loading TNAs...', 'Memuat TNA...') : $l('No TNA found for selected filter', 'Tidak ada TNA sesuai filter') }}
            </option>
            <option v-for="t in tnaOptions" :key="t.id" :value="t.id">
              {{ t.proposal_code }} (FY {{ t.year }}) • {{ t.programs_count }} {{ $l('Programs', 'Program') }} • {{ t.classes_count }} {{ $l('Classes', 'Kelas') }} • {{ formatStatusLabel(t.status) }}
            </option>
          </select>

          <button
            v-if="selectedTnaId"
            type="button"
            @click="emit('open-tna', selectedTnaId)"
            class="px-3.5 py-2.5 rounded-xl bg-white/20 hover:bg-white/30 text-white text-xs font-bold flex items-center gap-1.5 transition cursor-pointer"
          >
            <span>{{ $l('Open TNA', 'Buka TNA') }}</span>
            <ExternalLink class="w-3.5 h-3.5" />
          </button>
        </div>
      </div>
    </div>

    <!-- Error alert -->
    <div v-if="errorMsg" class="p-3.5 rounded-2xl bg-rose-50 border border-rose-200 text-rose-800 text-xs font-semibold flex items-center justify-between">
      <span>{{ errorMsg }}</span>
      <button type="button" @click="errorMsg = ''" class="p-1 hover:bg-rose-100 rounded-full cursor-pointer"><X class="w-3.5 h-3.5" /></button>
    </div>

    <div v-if="loadingIndex && !selectedTnaNode" class="bg-white rounded-3xl p-14 border border-gray-100 flex flex-col items-center justify-center gap-3 text-gray-400">
      <Loader2 class="w-8 h-8 animate-spin text-[#0067AC]" />
      <p class="text-xs font-bold">{{ $l('Loading TNA Monitoring...', 'Memuat Monitoring TNA...') }}</p>
    </div>

    <div v-else-if="!selectedTnaNode" class="bg-white rounded-3xl p-14 border border-gray-100 text-center space-y-2">
      <Compass class="w-10 h-10 text-gray-300 mx-auto" />
      <p class="text-sm font-bold text-gray-700">{{ $l('Select a TNA above to view its full inheritance.', 'Pilih TNA di atas untuk memantau turunannya secara lengkap.') }}</p>
    </div>

    <template v-else>
      <!-- SELECTED TNA IDENTITY STRIP & 6 KPI CARDS -->
      <div class="bg-white rounded-3xl p-5 border border-gray-100 shadow-2xs space-y-4">
        <div class="flex flex-wrap items-center justify-between gap-3 pb-3 border-b border-gray-100">
          <div class="flex flex-wrap items-center gap-2.5">
            <span class="font-mono text-xs font-extrabold px-3 py-1 rounded-full bg-[#002855] text-white">
              {{ selectedTnaNode.proposal_code }}
            </span>
            <span v-if="selectedTnaNode.proposer_name" class="text-xs text-gray-500">
              &bull; {{ $l('Proposer:', 'Pengusul:') }} <strong class="text-gray-700">{{ selectedTnaNode.proposer_name }}</strong>
            </span>
          </div>

          <p v-if="selectedTnaNode.strategic_objective" class="text-xs text-gray-500 max-w-xl truncate">
            {{ selectedTnaNode.strategic_objective }}
          </p>
        </div>

        <div class="grid grid-cols-2 lg:grid-cols-6 gap-3.5">
          <div class="p-3.5 rounded-2xl bg-[#F8FAFC] border border-gray-100">
            <div class="flex items-center justify-between text-[10px] font-bold uppercase text-gray-400">
              <span>{{ $l('TNA Budget', 'Pagu TNA') }}</span>
              <Compass class="w-4 h-4 text-[#0067AC]" />
            </div>
            <p class="text-base font-extrabold font-mono text-[#002855] mt-1">
              {{ formatRupiah(selectedTnaNode.total_budget_approved || selectedTnaNode.total_budget_requested) }}
            </p>
            <p class="text-[10px] text-gray-500 mt-0.5">{{ selectedTnaNode.tna_items_count }} {{ $l('Needs Items', 'Item TNA') }}</p>
          </div>

          <div class="p-3.5 rounded-2xl bg-[#F8FAFC] border border-gray-100">
            <div class="flex items-center justify-between text-[10px] font-bold uppercase text-gray-400">
              <span>{{ $l('Programs & Classes', 'Program & Kelas') }}</span>
              <Layers class="w-4 h-4 text-indigo-600" />
            </div>
            <p class="text-xl font-extrabold text-gray-900 mt-1">
              {{ selectedTnaNode.programs_count }} <span class="text-sm text-gray-400">/ {{ selectedTnaNode.classes_count }}</span>
            </p>
            <p class="text-[10px] text-indigo-600 font-semibold mt-0.5">{{ selectedTnaNode.sessions_count }} {{ $l('Sessions', 'Sesi') }}</p>
          </div>

          <div class="p-3.5 rounded-2xl bg-[#F8FAFC] border border-gray-100 col-span-2">
            <div class="flex items-center justify-between text-[10px] font-bold uppercase text-gray-400">
              <span>{{ $l('Program RAB vs Realization', 'RAB Program vs Realisasi') }}</span>
              <Wallet class="w-4 h-4 text-emerald-600" />
            </div>
            <div class="flex items-baseline justify-between mt-1">
              <p class="text-base font-extrabold font-mono text-emerald-700">{{ formatRupiah(selectedTnaNode.realization_amount) }}</p>
              <span class="text-[11px] font-extrabold px-2 py-0.5 rounded-full bg-blue-50 text-[#0067AC]">{{ selectedTnaNode.absorption_pct }}%</span>
            </div>
            <div class="w-full h-1.5 rounded-full bg-gray-200 overflow-hidden mt-1.5">
              <div
                class="h-full rounded-full"
                :class="selectedTnaNode.remaining_budget < 0 ? 'bg-rose-500' : 'bg-emerald-500'"
                :style="{ width: Math.min(100, selectedTnaNode.absorption_pct) + '%' }"
              ></div>
            </div>
            <div class="flex justify-between text-[10px] font-mono text-gray-500 mt-1">
              <span>RAB: {{ formatRupiah(selectedTnaNode.programs_budget_total) }}</span>
              <span :class="selectedTnaNode.remaining_budget < 0 ? 'text-rose-600 font-bold' : 'text-emerald-700 font-bold'">
                {{ $l('Bal:', 'Sisa:') }} {{ formatVariance(selectedTnaNode.remaining_budget) }}
              </span>
            </div>
          </div>

          <div class="p-3.5 rounded-2xl bg-[#F8FAFC] border border-gray-100">
            <div class="flex items-center justify-between text-[10px] font-bold uppercase text-gray-400">
              <span>{{ $l('Score & Eval', 'Nilai & Evaluasi') }}</span>
              <Star class="w-4 h-4 text-amber-500" />
            </div>
            <template v-if="selectedTnaNode.avg_final_score !== null || selectedTnaNode.avg_eval_overall !== null || selectedTnaNode.avg_pre_test !== null || selectedTnaNode.avg_post_test !== null">
              <div class="flex items-baseline gap-1.5 mt-1">
                <p class="text-lg font-extrabold text-gray-900">{{ formatScore(selectedTnaNode.avg_final_score) }}</p>
                <span v-if="selectedTnaNode.avg_eval_overall !== null && selectedTnaNode.avg_eval_overall !== undefined" class="text-xs font-bold text-amber-600">
                  {{ formatRating(selectedTnaNode.avg_eval_overall) }}★
                </span>
              </div>
              <p class="text-[10px] text-gray-500 mt-0.5">
                <template v-if="selectedTnaNode.avg_pre_test !== null || selectedTnaNode.avg_post_test !== null">
                  Pre {{ formatScore(selectedTnaNode.avg_pre_test) }} &rarr; Post {{ formatScore(selectedTnaNode.avg_post_test) }}
                </template>
                <template v-else>
                  {{ $l('No test scores yet', 'Belum ada nilai tes') }}
                </template>
              </p>
            </template>
            <template v-else>
              <p class="text-sm font-bold text-gray-400 mt-1.5">
                {{ $l('No data yet', 'Belum ada data') }}
              </p>
              <p class="text-[10px] text-gray-400 mt-0.5">
                {{ $l('No scores or evaluations yet', 'Belum ada nilai & evaluasi') }}
              </p>
            </template>
          </div>

          <div class="p-3.5 rounded-2xl bg-[#F8FAFC] border border-gray-100">
            <div class="flex items-center justify-between text-[10px] font-bold uppercase text-gray-400">
              <span>{{ $l('Certificates Issued', 'Sertifikat Terbit') }}</span>
              <GraduationCap class="w-4 h-4 text-purple-600" />
            </div>
            <p class="text-xl font-extrabold text-purple-700 mt-1">
              {{ selectedTnaNode.certificates_count }} <span class="text-xs text-gray-400">/ {{ selectedTnaNode.participants_count }}</span>
            </p>
            <p class="text-[10px] text-gray-500 mt-0.5">{{ selectedTnaNode.passed_count }} {{ $l('Passed', 'Lulus') }}</p>
          </div>
        </div>
      </div>

      <!-- VIEW TABS: FULL INHERITANCE OR FOCUSED SECTION -->
      <div class="bg-white rounded-2xl p-2 border border-gray-100 shadow-2xs flex flex-wrap xl:flex-nowrap items-center justify-between gap-2">
        <div class="flex flex-wrap items-center gap-1 min-w-0">
          <button
            v-for="tab in [
              { id: 'ALL', label: $l('Full View', 'Semua Turunan') },
              { id: 'HIERARCHY', label: $l(`Programs & Classes (${selectedTnaNode.programs_count}/${selectedTnaNode.classes_count})`, `Program & Kelas (${selectedTnaNode.programs_count}/${selectedTnaNode.classes_count})`) },
              { id: 'BUDGET', label: $l('Budget (RAB)', 'Rincian RAB') },
              { id: 'TRANSFERS', label: $l(`Transfers (${budgetTransfersList.length})`, `Transfer Anggaran (${budgetTransfersList.length})`) },
              { id: 'EVALUATIONS', label: $l(`Evaluations (${selectedTnaNode.eval_count})`, `Evaluasi (${selectedTnaNode.eval_count})`) },
              { id: 'PARTICIPANTS', label: $l(`Participants (${selectedTnaNode.participants_count})`, `Peserta & Sertifikat (${selectedTnaNode.participants_count})`) },
              { id: 'PAYMENTS', label: $l(`Payments (${activeDrillData?.payment_details?.length || 0})`, `Pembayaran (${activeDrillData?.payment_details?.length || 0})`) },
              { id: 'TIMELINE', label: $l(`Activity Timeline (${milestonesList.length})`, `Riwayat Aktivitas (${milestonesList.length})`) }
            ]"
            :key="tab.id"
            type="button"
            @click="activeSection = tab.id"
            class="px-3 py-1.5 rounded-xl text-[11px] font-bold transition cursor-pointer whitespace-nowrap"
            :class="activeSection === tab.id ? 'bg-[#0067AC] text-white shadow-xs' : 'text-gray-600 hover:bg-gray-100'"
          >
            {{ tab.label }}
          </button>
        </div>

        <div class="flex items-center gap-1.5 shrink-0 ml-auto">
          <button
            type="button"
            @click="expandAllSections"
            :title="$l('Expand All Tables', 'Buka Semua Tabel')"
            :aria-label="$l('Expand All Tables', 'Buka Semua Tabel')"
            class="w-8 h-8 rounded-xl bg-gray-100 hover:bg-[#EBF4FC] text-gray-600 hover:text-[#0067AC] flex items-center justify-center cursor-pointer transition"
          >
            <ChevronsUpDown class="w-4 h-4" />
          </button>
          <button
            type="button"
            @click="collapseAllSections"
            :title="$l('Collapse All Tables', 'Tutup Semua Tabel')"
            :aria-label="$l('Collapse All Tables', 'Tutup Semua Tabel')"
            class="w-8 h-8 rounded-xl bg-gray-100 hover:bg-[#EBF4FC] text-gray-600 hover:text-[#0067AC] flex items-center justify-center cursor-pointer transition"
          >
            <ChevronsDownUp class="w-4 h-4" />
          </button>
        </div>
      </div>

      <!-- LOADING INDICATOR FOR LAZY DETAIL -->
      <div v-if="loadingDrill" class="bg-white rounded-2xl p-4 border border-blue-100 flex items-center gap-2.5 text-xs font-bold text-[#0067AC]">
        <Loader2 class="w-4 h-4 animate-spin" />
        <span>{{ $l('Loading full TNA inheritance details...', 'Memuat seluruh data turunan TNA...') }}</span>
      </div>

      <!-- SECTION 1: TNA ITEMS (INHERITANCE ROOT) -->
      <div v-if="(activeSection === 'ALL' || activeSection === 'HIERARCHY') && activeDrillData?.proposal?.items?.length" class="bg-white rounded-3xl border border-gray-200/80 shadow-2xs overflow-hidden">
        <div
          @click="toggleSection('ITEMS')"
          class="px-5 py-3.5 bg-[#F8FAFC] flex items-center justify-between cursor-pointer select-none hover:bg-blue-50/30 transition"
          :class="{ 'border-b border-gray-200': isSectionOpen('ITEMS') }"
        >
          <h4 class="text-xs font-extrabold uppercase tracking-wider text-[#002855] flex items-center gap-2">
            <Compass class="w-4 h-4 text-[#0067AC]" />
            <span>{{ $l('Level 1 — TNA Needs Items', 'Level 1 — Rincian Kebutuhan Pelatihan (Item TNA)') }} ({{ activeDrillData.proposal.items.length }})</span>
          </h4>
          <ChevronDown v-if="isSectionOpen('ITEMS')" class="w-4 h-4 text-gray-400 shrink-0" />
          <ChevronRight v-else class="w-4 h-4 text-gray-400 shrink-0" />
        </div>
        <template v-if="isSectionOpen('ITEMS')">
        <div class="overflow-x-auto">
          <table class="w-full text-xs">
            <thead class="bg-gray-100/80 text-[10px] uppercase text-gray-500 font-bold">
              <tr>
                <th class="px-4 py-2.5 text-left">#</th>
                <th class="px-4 py-2.5 text-left">{{ $l('Recommended Program / Need', 'Kebutuhan / Rekomendasi Program') }}</th>
                <th class="px-4 py-2.5 text-left">{{ $l('Category', 'Kategori') }}</th>
                <th class="px-4 py-2.5 text-center">{{ $l('Quarter', 'Kuartal') }}</th>
                <th class="px-4 py-2.5 text-right">{{ $l('Target Pax', 'Target Peserta') }}</th>
                <th class="px-4 py-2.5 text-right">{{ $l('Allocated Budget', 'Anggaran Dialokasikan') }}</th>
                <th class="px-4 py-2.5 text-right">{{ $l('Realization', 'Realisasi') }}</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
              <tr v-for="(item, idx) in paginatedTnaItems" :key="item.id" class="hover:bg-blue-50/20">
                <td class="px-4 py-2.5 font-mono text-gray-400">{{ (tnaItemsPage - 1) * tnaItemsPerPage + idx + 1 }}</td>
                <td class="px-4 py-2.5 font-bold text-gray-900">{{ item.recommended_program || '-' }}</td>
                <td class="px-4 py-2.5 text-gray-600">
                  {{ item.category?.name || item.category_name || '-' }}
                  <span v-if="item.sub_category?.name || item.sub_category_name" class="text-gray-400">/ {{ item.sub_category?.name || item.sub_category_name }}</span>
                </td>
                <td class="px-4 py-2.5 text-center font-mono">{{ item.execution_quarter || '-' }}</td>
                <td class="px-4 py-2.5 text-right font-mono">{{ item.target_participants_count || 0 }}</td>
                <td class="px-4 py-2.5 text-right font-mono font-bold text-[#002855]">{{ formatRupiah(item.budget || item.estimated_cost || 0) }}</td>
                <td class="px-4 py-2.5 text-right font-mono font-bold text-emerald-700">{{ formatRupiah(item.realization_amount || 0) }}</td>
              </tr>
            </tbody>
          </table>
        </div>
        <TablePagination
          :total-items="activeDrillData.proposal.items.length"
          v-model:page="tnaItemsPage"
          v-model:per-page="tnaItemsPerPage"
        />
        </template>
      </div>

      <!-- SECTION 2: TNA BUDGET TRANSFERS (RIGHT AFTER TNA ITEMS) -->
      <div v-if="activeSection === 'ALL' || activeSection === 'TRANSFERS'" class="bg-white rounded-3xl border border-gray-200/80 shadow-2xs overflow-hidden">
        <div
          @click="toggleSection('TRANSFERS')"
          class="px-5 py-3.5 bg-[#F8FAFC] flex flex-wrap items-center justify-between gap-2 cursor-pointer select-none hover:bg-blue-50/30 transition"
          :class="{ 'border-b border-gray-200': isSectionOpen('TRANSFERS') }"
        >
          <h4 class="text-xs font-extrabold uppercase tracking-wider text-[#002855] flex items-center gap-2">
            <ArrowRightLeft class="w-4 h-4 text-purple-600" />
            <span>{{ $l('Level 2 — TNA Budget Transfers', 'Level 2 — Riwayat Transfer Anggaran TNA') }} ({{ budgetTransfersList.length }})</span>
          </h4>
          <div class="flex items-center gap-3">
            <span class="font-mono text-xs font-extrabold text-purple-700">{{ $l('Total:', 'Total:') }} {{ formatRupiah(totalBudgetTransferAmount) }}</span>
            <ChevronDown v-if="isSectionOpen('TRANSFERS')" class="w-4 h-4 text-gray-400 shrink-0" />
            <ChevronRight v-else class="w-4 h-4 text-gray-400 shrink-0" />
          </div>
        </div>
        <template v-if="isSectionOpen('TRANSFERS')">
        <div class="overflow-x-auto">
          <table class="w-full text-[11px] whitespace-nowrap">
            <thead class="bg-gray-100 text-[10px] uppercase text-gray-500 font-bold">
              <tr>
                <th class="px-4 py-2 text-left">{{ $l('Transfer Code & Date', 'Kode & Tanggal') }}</th>
                <th class="px-3 py-2 text-left">{{ $l('Source -> Destination Program', 'Program Asal -> Tujuan') }}</th>
                <th class="px-3 py-2 text-left">{{ $l('Reason / Memo', 'Alasan / Memo') }}</th>
                <th class="px-3 py-2 text-left">{{ $l('Actor & Approver', 'Pengusul & Penyetuju') }}</th>
                <th class="px-3 py-2 text-center">{{ $l('Status', 'Status') }}</th>
                <th class="px-4 py-2 text-right">{{ $l('Transfer Amount', 'Nominal Transfer') }}</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
              <tr v-for="tr in paginatedBudgetTransfers" :key="`tr-${tr.id}`" class="hover:bg-purple-50/20">
                <td class="px-4 py-2.5 font-mono">
                  <strong class="text-[#0067AC]">{{ tr.transfer_code }}</strong>
                  <span class="block text-[10px] text-gray-400">
                    {{ tr.transferred_at ? String(tr.transferred_at).slice(0, 16).replace('T', ' ') : (tr.created_at ? String(tr.created_at).slice(0, 16).replace('T', ' ') : '-') }}
                  </span>
                </td>
                <td class="px-3 py-2.5 whitespace-normal min-w-[220px]">
                  <div class="text-gray-600">{{ tr.source_program_name || '-' }}</div>
                  <div class="font-bold text-gray-900">&rarr; {{ tr.destination_program_name || '-' }}</div>
                </td>
                <td class="px-3 py-2.5 whitespace-normal max-w-[240px]">
                  <p class="text-gray-700">{{ tr.reason || '-' }}</p>
                  <span v-if="tr.memo_document_name" class="inline-block mt-0.5 px-2 py-0.5 rounded bg-blue-50 text-[#0067AC] text-[10px] font-semibold">
                    {{ tr.memo_document_name }}
                  </span>
                </td>
                <td class="px-3 py-2.5 text-gray-600">
                  <div>{{ tr.transferred_by?.name || '-' }}</div>
                  <div v-if="tr.approved_by?.name" class="text-[10px] text-emerald-700">
                    {{ $l('Approved:', 'Disetujui:') }} {{ tr.approved_by.name }}
                  </div>
                </td>
                <td class="px-3 py-2.5 text-center">
                  <span class="px-2 py-0.5 rounded-full text-[10px] font-bold border" :class="statusBadgeClass(tr.status)">
                    {{ formatStatusLabel(tr.status) }}
                  </span>
                </td>
                <td class="px-4 py-2.5 text-right font-mono font-extrabold text-purple-700">
                  {{ formatRupiah(tr.transfer_amount) }}
                </td>
              </tr>
              <tr v-if="!budgetTransfersList.length">
                <td colspan="6" class="px-4 py-6 text-center text-gray-400">
                  {{ $l('No budget transfers recorded for this TNA.', 'Belum ada transfer anggaran pada TNA ini.') }}
                </td>
              </tr>
            </tbody>
          </table>
        </div>
        <TablePagination
          :total-items="budgetTransfersList.length"
          v-model:page="transferPage"
          v-model:per-page="transferPerPage"
        />
        </template>
      </div>

      <!-- SECTION 3: PROGRAMS -> CLASS BATCHES FULL HIERARCHY -->
      <div v-if="activeSection === 'ALL' || activeSection === 'HIERARCHY'" class="bg-white rounded-3xl border border-gray-200/80 shadow-2xs overflow-hidden">
        <div
          @click="toggleSection('HIERARCHY')"
          class="px-5 py-3.5 bg-[#F8FAFC] flex flex-wrap items-center justify-between gap-3 cursor-pointer select-none hover:bg-blue-50/30 transition"
          :class="{ 'border-b border-gray-200': isSectionOpen('HIERARCHY') }"
        >
          <h4 class="text-xs font-extrabold uppercase tracking-wider text-[#002855] flex items-center gap-2">
            <Layers class="w-4 h-4 text-[#0067AC]" />
            <span>{{ $l('Level 3 & 4 — Training Programs & Class Batches Inheritance', 'Level 3 & 4 — Turunan Program Pelatihan & Kelas Batch') }}</span>
          </h4>
          <div class="flex items-center gap-3 w-full sm:w-auto">
            <div class="relative flex-1 sm:w-80" @click.stop>
              <Search class="w-3.5 h-3.5 text-gray-400 absolute left-3 top-1/2 -translate-y-1/2" />
              <input
                v-model="programSearch"
                type="text"
                :placeholder="$l('Search program, class, or PIC...', 'Cari program, kelas, atau penanggung jawab...')"
                class="w-full pl-8 pr-7 py-1.5 rounded-full border border-gray-200 bg-white text-xs focus:ring-2 focus:ring-[#0067AC] focus:border-[#0067AC] outline-none"
              />
              <button
                v-if="programSearch"
                type="button"
                @click="programSearch = ''"
                class="absolute right-2.5 top-1/2 -translate-y-1/2 text-gray-400 hover:text-gray-600 cursor-pointer"
              >
                <X class="w-3.5 h-3.5" />
              </button>
            </div>
            <ChevronDown v-if="isSectionOpen('HIERARCHY')" class="w-4 h-4 text-gray-400 shrink-0" />
            <ChevronRight v-else class="w-4 h-4 text-gray-400 shrink-0" />
          </div>
        </div>

        <div v-if="isSectionOpen('HIERARCHY')" class="p-4 space-y-3">
        <div v-if="!selectedTnaNode.programs?.length" class="bg-white rounded-3xl p-8 border border-dashed border-gray-200 text-center text-xs text-gray-400">
          {{ $l('No Training Programs have been created under this TNA yet.', 'Belum ada Program Pelatihan yang diturunkan dari TNA ini.') }}
        </div>

        <div v-else-if="!filteredPrograms.length" class="bg-white rounded-3xl p-8 border border-dashed border-gray-200 text-center text-xs text-gray-400">
          {{ $l('No programs or classes match your search.', 'Tidak ada program atau kelas yang cocok dengan pencarian.') }}
        </div>

        <div
          v-for="prog in filteredPrograms"
          :key="prog.id"
          class="bg-white rounded-3xl border border-gray-200/90 shadow-2xs overflow-hidden"
        >
          <!-- Program Row -->
          <div
            class="p-4 flex flex-col lg:flex-row lg:items-center justify-between gap-3 cursor-pointer hover:bg-[#F8FAFC] transition"
            @click="toggleProgram(prog.id)"
          >
            <div class="flex items-start gap-3 min-w-0 flex-1">
              <button type="button" class="w-8 h-8 rounded-full bg-[#EBF4FC] text-[#0067AC] flex items-center justify-center shrink-0 mt-0.5 cursor-pointer">
                <ChevronDown v-if="expandedPrograms.has(prog.id)" class="w-4 h-4" />
                <ChevronRight v-else class="w-4 h-4" />
              </button>
              <div class="min-w-0 flex-1">
                <div class="flex flex-wrap items-center gap-2">
                  <span class="font-mono text-xs font-extrabold px-2.5 py-0.5 rounded-full bg-blue-50 text-[#0067AC] border border-blue-200">
                    {{ prog.program_code }}
                  </span>
                  <span class="text-sm font-extrabold text-gray-900">{{ prog.title }}</span>
                  <span class="text-[10px] font-bold px-2 py-0.5 rounded-full bg-indigo-50 text-indigo-700">
                    {{ prog.execution_type === 'OPEN_FOR_ALL' ? 'OPEN FOR ALL' : 'BATCH' }}
                  </span>
                  <span class="text-[10px] font-bold px-2 py-0.5 rounded-full border" :class="statusBadgeClass(prog.status)">
                    {{ formatStatusLabel(prog.status) }}
                  </span>
                </div>
                <div class="flex flex-wrap items-center gap-3 text-[11px] text-gray-500 mt-1">
                  <span v-if="prog.category">{{ prog.category }}</span>
                  <span v-if="prog.facilitator">&bull; {{ prog.facilitator }}</span>
                  <span>&bull; <strong>{{ prog.classes_count }}</strong> {{ $l('Classes', 'Kelas') }}</span>
                  <span>&bull; <strong>{{ prog.participants_count }}</strong> {{ $l('Participants', 'Peserta') }} ({{ prog.passed_count }} {{ $l('Passed', 'Lulus') }})</span>
                  <span class="text-purple-700 font-bold">&bull; {{ prog.certificates_count }} {{ $l('Certs', 'Sertifikat') }}</span>
                  <span v-if="prog.avg_eval_overall" class="text-amber-700 font-bold">&bull; ★ {{ formatRating(prog.avg_eval_overall) }}</span>
                </div>
              </div>
            </div>

            <div class="flex items-center gap-4 shrink-0" @click.stop>
              <div class="text-right font-mono text-xs">
                <div><span class="text-gray-400">RAB: </span><strong class="text-gray-900">{{ formatRupiah(prog.total_budget) }}</strong></div>
                <div>
                  <span class="text-gray-400">{{ $l('Real:', 'Real:') }} </span>
                  <strong :class="prog.remaining_budget < 0 ? 'text-rose-600' : 'text-emerald-700'">{{ formatRupiah(prog.realization_amount) }}</strong>
                  <span class="text-[10px] text-gray-500"> ({{ prog.absorption_pct }}%)</span>
                </div>
              </div>
              <button
                type="button"
                @click="emit('open-program', prog.id)"
                class="px-3 py-1.5 rounded-full bg-gray-100 hover:bg-[#0067AC] hover:text-white text-gray-700 text-xs font-bold flex items-center gap-1 transition cursor-pointer"
              >
                <span>{{ $l('Open Program', 'Buka Program') }}</span>
                <ExternalLink class="w-3 h-3" />
              </button>
            </div>
          </div>

          <!-- Class Batches under Program -->
          <div v-if="expandedPrograms.has(prog.id)" class="border-t border-gray-100 bg-[#FAFCFF] overflow-x-auto">
            <table v-if="prog.classes?.length" class="w-full text-[11px] whitespace-nowrap">
              <thead class="bg-gray-100/80 text-gray-600 font-bold uppercase text-[10px]">
                <tr>
                  <th class="px-4 py-2.5 text-left">{{ $l('Class / Batch', 'Kelas / Batch') }}</th>
                  <th class="px-3 py-2.5 text-left">{{ $l('Schedule & Trainer', 'Jadwal & Pengajar') }}</th>
                  <th class="px-3 py-2.5 text-left">{{ $l('Person in Charge', 'Penanggung Jawab') }}</th>
                  <th class="px-3 py-2.5 text-center">{{ $l('Status', 'Status') }}</th>
                  <th class="px-3 py-2.5 text-right">{{ $l('Participants', 'Peserta') }}</th>
                  <th class="px-3 py-2.5 text-right">{{ $l('Attend %', 'Hadir %') }}</th>
                  <th class="px-3 py-2.5 text-right">{{ $l('Pre / Post / Final', 'Pre / Post / Akhir') }}</th>
                  <th class="px-3 py-2.5 text-right">{{ $l('Class Eval', 'Evaluasi') }}</th>
                  <th class="px-3 py-2.5 text-right">{{ $l('Certificates', 'Sertifikat') }}</th>
                  <th class="px-3 py-2.5 text-right">{{ $l('Realization', 'Realisasi') }}</th>
                  <th class="px-3 py-2.5 text-center">{{ $l('Action', 'Aksi') }}</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-gray-100">
                <tr v-for="cls in paginateSlice(prog.classes, classPageMap[prog.id] || 1, classPerPageMap[prog.id] || 10)" :key="cls.id" class="hover:bg-blue-50/30">
                  <td class="px-4 py-2.5">
                    <div class="font-mono font-extrabold text-[#0067AC]">{{ cls.class_code }}</div>
                    <div class="font-semibold text-gray-800">{{ cls.batch_name }}</div>
                  </td>
                  <td class="px-3 py-2.5 text-gray-600">
                    <div>{{ cls.start_date || '-' }} &rarr; {{ cls.end_date || '-' }}</div>
                    <div class="text-[10px] text-gray-400">{{ cls.method || '-' }} &bull; {{ cls.trainer_name || '-' }} &bull; {{ cls.sessions_count }} {{ $l('sessions', 'sesi') }}</div>
                  </td>
                  <td class="px-3 py-2.5 text-gray-700">
                    <span
                      class="block truncate max-w-[160px] font-medium"
                      :title="cls.pic_display || cls.pic_name || '-'"
                    >
                      {{ cls.pic_display || cls.pic_name || '-' }}
                    </span>
                  </td>
                  <td class="px-3 py-2.5 text-center">
                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold border" :class="statusBadgeClass(cls.dual_control_status)">{{ formatStatusLabel(cls.dual_control_status) }}</span>
                  </td>
                  <td class="px-3 py-2.5 text-right font-mono">
                    <strong>{{ cls.participants_count }}</strong>
                    <span class="text-[10px] text-emerald-700 block">{{ cls.passed_count }} {{ $l('passed', 'lulus') }}</span>
                  </td>
                  <td class="px-3 py-2.5 text-right font-mono">{{ cls.avg_attendance !== null ? `${cls.avg_attendance}%` : '-' }}</td>
                  <td class="px-3 py-2.5 text-right font-mono">
                    <template v-if="cls.avg_pre_test != null || cls.avg_post_test != null || cls.avg_final_score != null">
                      <span class="text-gray-500">{{ formatScore(cls.avg_pre_test) }} &rarr; {{ formatScore(cls.avg_post_test) }}</span>
                      <strong class="block text-[#002855]">{{ $l('Fin:', 'Akhir:') }} {{ formatScore(cls.avg_final_score) }}</strong>
                    </template>
                    <span v-else class="font-sans text-[10px] text-gray-400 italic">{{ $l('No scores yet', 'Belum ada nilai') }}</span>
                  </td>
                  <td class="px-3 py-2.5 text-right font-mono">
                    <span v-if="cls.avg_eval_overall" class="inline-flex items-center gap-0.5 px-2 py-0.5 rounded-full bg-amber-50 text-amber-800 font-bold border border-amber-200">
                      <Star class="w-3 h-3 fill-amber-400 text-amber-500" />
                      {{ formatRating(cls.avg_eval_overall) }} ({{ cls.eval_count }})
                    </span>
                    <span v-else class="text-gray-400">-</span>
                  </td>
                  <td class="px-3 py-2.5 text-right font-mono">
                    <span class="px-2 py-0.5 rounded-full bg-purple-50 text-purple-700 font-extrabold border border-purple-200">{{ cls.certificates_count }}</span>
                  </td>
                  <td class="px-3 py-2.5 text-right font-mono font-bold text-emerald-700">{{ formatRupiah(cls.realized_amount) }}</td>
                  <td class="px-3 py-2.5 text-center">
                    <button
                      type="button"
                      @click="emit('open-class', cls.id)"
                      class="px-2.5 py-1 rounded-full bg-white hover:bg-[#0067AC] hover:text-white text-[#0067AC] border border-blue-200 text-[10px] font-bold transition cursor-pointer"
                    >
                      {{ $l('Open Class', 'Buka Kelas') }}
                    </button>
                  </td>
                </tr>
              </tbody>
            </table>
            <TablePagination
              v-if="prog.classes?.length"
              :total-items="prog.classes.length"
              :page="classPageMap[prog.id] || 1"
              :per-page="classPerPageMap[prog.id] || 10"
              @update:page="classPageMap[prog.id] = $event"
              @update:per-page="classPerPageMap[prog.id] = $event"
            />
            <div v-else class="p-4 text-center text-[11px] text-gray-400">
              {{ $l('No class batches scheduled under this program yet.', 'Belum ada kelas/batch untuk program ini.') }}
            </div>
          </div>
        </div>
        </div>
      </div>

      <!-- SECTION 3: PROGRAM BUDGET RAB BREAKDOWN -->
      <div v-if="(activeSection === 'ALL' || activeSection === 'BUDGET') && activeDrillData?.programs?.length" class="bg-white rounded-3xl border border-gray-200/80 shadow-2xs overflow-hidden">
        <div
          @click="toggleSection('BUDGET')"
          class="px-5 py-3.5 bg-[#F8FAFC] flex items-center justify-between cursor-pointer select-none hover:bg-blue-50/30 transition"
          :class="{ 'border-b border-gray-200': isSectionOpen('BUDGET') }"
        >
          <h4 class="text-xs font-extrabold uppercase tracking-wider text-[#002855] flex items-center gap-2">
            <Wallet class="w-4 h-4 text-emerald-600" />
            <span>{{ $l('Level 5 — Program Budget Breakdown (RAB)', 'Level 5 — Rincian Komponen Anggaran Program (RAB)') }}</span>
          </h4>
          <ChevronDown v-if="isSectionOpen('BUDGET')" class="w-4 h-4 text-gray-400 shrink-0" />
          <ChevronRight v-else class="w-4 h-4 text-gray-400 shrink-0" />
        </div>
        <div v-if="isSectionOpen('BUDGET')" class="p-4 space-y-3">
        <div v-for="prog in activeDrillData.programs" :key="`rab-${prog.id}`" class="bg-white border border-gray-200 rounded-3xl overflow-hidden shadow-2xs">
          <div
            @click="toggleRabProgram(prog.id)"
            class="px-5 py-3 bg-[#F8FAFC] flex flex-wrap items-center justify-between gap-2 cursor-pointer select-none hover:bg-blue-50/30 transition"
            :class="{ 'border-b border-gray-200': isRabProgramOpen(prog.id) }"
          >
            <div>
              <span class="font-mono text-xs font-extrabold text-[#0067AC]">{{ prog.program_code }}</span>
              <span class="text-xs font-extrabold text-gray-900 ml-2">{{ prog.title }}</span>
            </div>
            <div class="font-mono text-xs flex items-center gap-4">
              <span>RAB: <strong>{{ formatRupiah(prog.total_budget) }}</strong></span>
              <span class="text-emerald-700">{{ $l('Realization:', 'Realisasi:') }} <strong>{{ formatRupiah(prog.realization_amount) }}</strong></span>
              <ChevronDown v-if="isRabProgramOpen(prog.id)" class="w-4 h-4 text-gray-400 shrink-0" />
              <ChevronRight v-else class="w-4 h-4 text-gray-400 shrink-0" />
            </div>
          </div>
          <template v-if="isRabProgramOpen(prog.id)">
          <div class="overflow-x-auto">
            <table class="w-full text-xs">
              <thead class="bg-gray-100 text-[10px] uppercase text-gray-500 font-bold">
                <tr>
                  <th class="px-4 py-2 text-left">{{ $l('Cost Component', 'Komponen Biaya') }}</th>
                  <th class="px-4 py-2 text-right">{{ $l('Company/Vendor (Bulky)', 'Perusahaan/Vendor') }}</th>
                  <th class="px-4 py-2 text-right">{{ $l('Subtotal RAB', 'Subtotal RAB') }}</th>
                  <th class="px-4 py-2 text-left">{{ $l('Notes', 'Catatan') }}</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-gray-100">
                <tr v-for="bi in paginateSlice(prog.budget_items || [], rabPageMap[prog.id] || 1, rabPerPageMap[prog.id] || 10)" :key="bi.id">
                  <td class="px-4 py-2 font-semibold text-gray-800">{{ bi.description || bi.item_type }}</td>
                  <td class="px-4 py-2 text-right font-mono">{{ formatRupiah(bi.bulky_amount ?? bi.subtotal) }}</td>
                  <td class="px-4 py-2 text-right font-mono font-bold text-[#002855]">{{ formatRupiah(bi.subtotal) }}</td>
                  <td class="px-4 py-2 text-gray-500">{{ bi.notes || '-' }}</td>
                </tr>
                <tr v-if="!prog.budget_items?.length">
                  <td colspan="4" class="px-4 py-3 text-center text-gray-400">{{ $l('No granular RAB rows configured.', 'Belum ada rincian komponen RAB.') }}</td>
                </tr>
              </tbody>
            </table>
          </div>
          <TablePagination
            v-if="prog.budget_items?.length"
            :total-items="prog.budget_items.length"
            :page="rabPageMap[prog.id] || 1"
            :per-page="rabPerPageMap[prog.id] || 10"
            @update:page="rabPageMap[prog.id] = $event"
            @update:per-page="rabPerPageMap[prog.id] = $event"
          />
          </template>
        </div>
        </div>
      </div>

      <!-- SECTION 4: CLASS EVALUATIONS -->
      <div v-if="activeSection === 'ALL' || activeSection === 'EVALUATIONS'" class="bg-white rounded-3xl border border-gray-200/80 shadow-2xs overflow-hidden">
        <div
          @click="toggleSection('EVALUATIONS')"
          class="px-5 py-3.5 bg-[#F8FAFC] flex items-center justify-between cursor-pointer select-none hover:bg-blue-50/30 transition"
          :class="{ 'border-b border-gray-200': isSectionOpen('EVALUATIONS') }"
        >
          <h4 class="text-xs font-extrabold uppercase tracking-wider text-[#002855] flex items-center gap-2">
            <Star class="w-4 h-4 text-amber-500" />
            <span>{{ $l('Level 6 — Class Evaluations & Feedback', 'Level 6 — Evaluasi Kelas & Masukan Peserta') }}</span>
          </h4>
          <div class="flex items-center gap-3">
            <span class="text-xs font-bold text-amber-700">★ {{ formatRating(selectedTnaNode.avg_eval_overall) }} ({{ selectedTnaNode.eval_count }} {{ $l('responses', 'responden') }})</span>
            <ChevronDown v-if="isSectionOpen('EVALUATIONS')" class="w-4 h-4 text-gray-400 shrink-0" />
            <ChevronRight v-else class="w-4 h-4 text-gray-400 shrink-0" />
          </div>
        </div>
        <template v-if="isSectionOpen('EVALUATIONS')">
        <div class="overflow-x-auto">
          <table class="w-full text-xs">
            <thead class="bg-gray-100 text-[10px] uppercase text-gray-500 font-bold">
              <tr>
                <th class="px-4 py-2 text-left">{{ $l('Class', 'Kelas') }}</th>
                <th class="px-4 py-2 text-center">{{ $l('Respondents', 'Responden') }}</th>
                <th class="px-4 py-2 text-right">{{ $l('Instructor', 'Pengajar') }}</th>
                <th class="px-4 py-2 text-right">{{ $l('Material', 'Materi') }}</th>
                <th class="px-4 py-2 text-right">{{ $l('Committee', 'Panitia') }}</th>
                <th class="px-4 py-2 text-right">{{ $l('Overall ★', 'Rata-rata ★') }}</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
              <tr v-for="cls in paginatedEvalClasses" :key="`ev-${cls.id}`">
                <td class="px-4 py-2.5">
                  <span class="font-mono font-bold text-[#0067AC]">{{ cls.class_code }}</span>
                  <span class="text-gray-700 ml-2">{{ cls.batch_name }}</span>
                </td>
                <td class="px-4 py-2.5 text-center font-mono font-bold">{{ activeDrillData?.eval_by_class?.[cls.id]?.count || 0 }}</td>
                <td class="px-4 py-2.5 text-right font-mono">{{ formatRating(activeDrillData?.eval_by_class?.[cls.id]?.avg_instructor) }}</td>
                <td class="px-4 py-2.5 text-right font-mono">{{ formatRating(activeDrillData?.eval_by_class?.[cls.id]?.avg_material) }}</td>
                <td class="px-4 py-2.5 text-right font-mono">{{ formatRating(activeDrillData?.eval_by_class?.[cls.id]?.avg_committee) }}</td>
                <td class="px-4 py-2.5 text-right font-mono font-extrabold text-amber-700">{{ formatRating(activeDrillData?.eval_by_class?.[cls.id]?.avg_overall) }}</td>
              </tr>
              <tr v-if="!activeDrillData?.classes?.length">
                <td colspan="6" class="px-4 py-5 text-center text-gray-400">{{ $l('No classes or evaluations yet.', 'Belum ada kelas maupun evaluasi.') }}</td>
              </tr>
            </tbody>
          </table>
        </div>
        <TablePagination
          :total-items="(activeDrillData?.classes || []).length"
          v-model:page="evalPage"
          v-model:per-page="evalPerPage"
        />
        <div v-if="activeDrillData?.evaluations?.length" class="p-4 border-t border-gray-100 grid grid-cols-1 md:grid-cols-2 gap-2.5 bg-[#FAFCFF]">
          <div v-for="ev in activeDrillData.evaluations.slice(0, 8)" :key="ev.id" class="p-3 rounded-2xl bg-white border border-gray-200 text-xs">
            <div class="flex items-center justify-between font-bold text-gray-800">
              <span>{{ ev.enrollment?.participant_name || '-' }} ({{ ev.training_class?.class_code }})</span>
              <span class="text-amber-600">★ {{ formatRating(ev.overall_avg ?? ev.instructor_rating) }}</span>
            </div>
            <p class="text-gray-600 mt-1">{{ ev.feedback_notes || '-' }}</p>
          </div>
        </div>
        </template>
      </div>

      <!-- SECTION 5: PARTICIPANTS, SCORES & CERTIFICATES -->
      <div v-if="activeSection === 'ALL' || activeSection === 'PARTICIPANTS'" class="bg-white rounded-3xl border border-gray-200/80 shadow-2xs overflow-hidden">
        <div
          @click="toggleSection('PARTICIPANTS')"
          class="px-5 py-3.5 bg-[#F8FAFC] flex flex-wrap items-center justify-between gap-3 cursor-pointer select-none hover:bg-blue-50/30 transition"
          :class="{ 'border-b border-gray-200': isSectionOpen('PARTICIPANTS') }"
        >
          <h4 class="text-xs font-extrabold uppercase tracking-wider text-[#002855] flex items-center gap-2">
            <GraduationCap class="w-4 h-4 text-purple-600" />
            <span>{{ $l('Level 7 — Participants, Scores & Issued Certificates', 'Level 7 — Daftar Peserta, Nilai & Sertifikat Terbit') }} ({{ filteredParticipants.length }})</span>
          </h4>
          <div class="flex items-center gap-3 w-full sm:w-auto">
            <div class="relative flex-1 sm:w-72" @click.stop>
              <Search class="w-3.5 h-3.5 text-gray-400 absolute left-3 top-1/2 -translate-y-1/2" />
              <input
                v-model="participantSearch"
                type="text"
                :placeholder="$l('Filter NIK, Name, Class, Certificate No...', 'Cari NIK, Nama, Kelas, No Sertifikat...')"
                class="w-full pl-8 pr-3 py-1.5 bg-white border border-gray-200 rounded-full text-xs focus:border-[#0067AC] focus:outline-none"
              />
            </div>
            <ChevronDown v-if="isSectionOpen('PARTICIPANTS')" class="w-4 h-4 text-gray-400 shrink-0" />
            <ChevronRight v-else class="w-4 h-4 text-gray-400 shrink-0" />
          </div>
        </div>
        <template v-if="isSectionOpen('PARTICIPANTS')">
        <div class="overflow-x-auto">
          <table class="w-full text-[11px] whitespace-nowrap">
            <thead class="bg-gray-100 text-[10px] uppercase text-gray-500 font-bold">
              <tr>
                <th class="px-4 py-2 text-left">{{ $l('Participant', 'Peserta') }}</th>
                <th class="px-3 py-2 text-left">{{ $l('Program / Class', 'Program / Kelas') }}</th>
                <th class="px-3 py-2 text-right">{{ $l('Attend %', 'Hadir %') }}</th>
                <th class="px-3 py-2 text-right">Pre / Post / Task</th>
                <th class="px-3 py-2 text-right">{{ $l('Final', 'Akhir') }}</th>
                <th class="px-3 py-2 text-center">{{ $l('Status', 'Status') }}</th>
                <th class="px-4 py-2 text-left">{{ $l('Certificate No & Date', 'No. & Tgl Sertifikat') }}</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
              <tr v-for="p in paginatedParticipants" :key="p.id" class="hover:bg-blue-50/20">
                <td class="px-4 py-2">
                  <div class="font-bold text-gray-900">{{ p.participant_name }}</div>
                  <div class="text-[10px] text-gray-500 font-mono">{{ p.nik }} &bull; {{ p.department || '-' }}</div>
                </td>
                <td class="px-3 py-2">
                  <div class="font-mono font-bold text-[#0067AC]">{{ p.class_code }}</div>
                  <div class="text-[10px] text-gray-500">{{ p.program_code }} &bull; {{ p.batch_name }}</div>
                </td>
                <td class="px-3 py-2 text-right font-mono">{{ p.attendance_percentage ?? '-' }}%</td>
                <td class="px-3 py-2 text-right font-mono text-gray-600">
                  <template v-if="p.pre_test_score != null || p.post_test_score != null || p.task_score != null">
                    {{ formatScore(p.pre_test_score) }} / {{ formatScore(p.post_test_score) }} / {{ formatScore(p.task_score) }}
                  </template>
                  <span v-else class="font-sans text-[10px] text-gray-400 italic">{{ $l('No scores yet', 'Belum ada nilai') }}</span>
                </td>
                <td class="px-3 py-2 text-right font-mono font-extrabold text-[#002855]">{{ formatScore(p.final_score) }}</td>
                <td class="px-3 py-2 text-center">
                  <span class="px-2 py-0.5 rounded-full text-[10px] font-bold border" :class="statusBadgeClass(p.completion_status)">
                    {{ formatStatusLabel(p.completion_status || 'ENROLLED') }}
                  </span>
                </td>
                <td class="px-4 py-2">
                  <div v-if="p.certificate_number" class="font-mono font-bold text-purple-700">
                    {{ p.certificate_number }}
                    <span class="block text-[10px] font-normal text-gray-400">{{ p.certificate_issued_at || '-' }}</span>
                  </div>
                  <span v-else class="text-gray-400">-</span>
                </td>
              </tr>
              <tr v-if="!filteredParticipants.length">
                <td colspan="7" class="px-4 py-6 text-center text-gray-400">{{ $l('No participants enrolled under this TNA yet.', 'Belum ada peserta terdaftar pada TNA ini.') }}</td>
              </tr>
            </tbody>
          </table>
        </div>
        <TablePagination
          :total-items="filteredParticipants.length"
          v-model:page="partPage"
          v-model:per-page="partPerPage"
        />
        </template>
      </div>

      <!-- SECTION 6: PAYMENT REALIZATION LEDGER -->
      <div v-if="activeSection === 'ALL' || activeSection === 'PAYMENTS'" class="bg-white rounded-3xl border border-gray-200/80 shadow-2xs overflow-hidden">
        <div
          @click="toggleSection('PAYMENTS')"
          class="px-5 py-3.5 bg-[#F8FAFC] flex items-center justify-between cursor-pointer select-none hover:bg-blue-50/30 transition"
          :class="{ 'border-b border-gray-200': isSectionOpen('PAYMENTS') }"
        >
          <h4 class="text-xs font-extrabold uppercase tracking-wider text-[#002855] flex items-center gap-2">
            <Wallet class="w-4 h-4 text-emerald-600" />
            <span>{{ $l('Level 8 — Financial Realization & Payment Details', 'Level 8 — Realisasi Pembayaran & Klaim Keuangan') }}</span>
          </h4>
          <div class="flex items-center gap-3">
            <span class="font-mono text-xs font-extrabold text-emerald-700">{{ formatRupiah(selectedTnaNode.realization_amount) }}</span>
            <ChevronDown v-if="isSectionOpen('PAYMENTS')" class="w-4 h-4 text-gray-400 shrink-0" />
            <ChevronRight v-else class="w-4 h-4 text-gray-400 shrink-0" />
          </div>
        </div>
        <template v-if="isSectionOpen('PAYMENTS')">
        <div class="overflow-x-auto">
          <table class="w-full text-[11px] whitespace-nowrap">
            <thead class="bg-gray-100 text-[10px] uppercase text-gray-500 font-bold">
              <tr>
                <th class="px-4 py-2 text-left">{{ $l('Detail / Form No', 'No Detail / Form') }}</th>
                <th class="px-3 py-2 text-left">{{ $l('Program / Class', 'Program / Kelas') }}</th>
                <th class="px-3 py-2 text-left">{{ $l('Category & Payee', 'Kategori & Penerima') }}</th>
                <th class="px-3 py-2 text-center">{{ $l('Status', 'Status') }}</th>
                <th class="px-4 py-2 text-right">{{ $l('Net Transfer', 'Nominal Transfer') }}</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
              <tr v-for="pd in paginatedPaymentDetails" :key="`pd-${pd.id}`">
                <td class="px-4 py-2 font-mono">
                  <strong class="text-[#0067AC]">{{ pd.detail_number }}</strong>
                  <span v-if="pd.payment_form?.form_number" class="block text-[10px] text-emerald-700">{{ pd.payment_form.form_number }}</span>
                </td>
                <td class="px-3 py-2">
                  <span class="font-bold text-gray-800">{{ pd.program_code }}</span>
                  <span class="block text-[10px] text-gray-400">{{ pd.cls_code || '-' }}</span>
                </td>
                <td class="px-3 py-2">
                  <span class="font-semibold text-gray-800">{{ pd.category }}</span>
                  <span class="block text-[10px] text-gray-500">{{ pd.acc_name || pd.pic_name || '-' }} ({{ pd.nik_or_acc_no || '-' }})</span>
                </td>
                <td class="px-3 py-2 text-center">
                  <span class="px-2 py-0.5 rounded-full text-[10px] font-bold border" :class="statusBadgeClass(pd.validation_status)">{{ formatStatusLabel(pd.validation_status) }}</span>
                </td>
                <td class="px-4 py-2 text-right font-mono font-extrabold text-emerald-700">{{ formatRupiah(pd.total_transfer ?? pd.amount) }}</td>
              </tr>
              <tr v-for="trx in paginatedPaymentTransactions" :key="`trx-${trx.id}`">
                <td class="px-4 py-2 font-mono font-bold text-[#0067AC]">{{ trx.trx_number }}</td>
                <td class="px-3 py-2">
                  <span class="font-bold text-gray-800">{{ trx.training_program?.program_code || '-' }}</span>
                  <span class="block text-[10px] text-gray-400">{{ trx.training_class?.class_code || '-' }}</span>
                </td>
                <td class="px-3 py-2">
                  <span class="font-semibold text-gray-800">{{ trx.category }}</span>
                  <span class="block text-[10px] text-gray-500">{{ trx.description }}</span>
                </td>
                <td class="px-3 py-2 text-center">
                  <span class="px-2 py-0.5 rounded-full text-[10px] font-bold border" :class="statusBadgeClass(trx.status)">{{ formatStatusLabel(trx.status) }}</span>
                </td>
                <td class="px-4 py-2 text-right font-mono font-extrabold text-emerald-700">{{ formatRupiah(trx.amount) }}</td>
              </tr>
              <tr v-if="!activeDrillData?.payment_details?.length && !activeDrillData?.transactions?.length">
                <td colspan="5" class="px-4 py-6 text-center text-gray-400">{{ $l('No payment realizations recorded yet.', 'Belum ada realisasi pembayaran.') }}</td>
              </tr>
            </tbody>
          </table>
        </div>
        <TablePagination
          :total-items="paymentTotalCount"
          v-model:page="payPage"
          v-model:per-page="payPerPage"
        />
        </template>
      </div>

      <!-- SECTION 7: ACTIVITY TIMELINE & APPROVAL LOG -->
      <div v-if="activeSection === 'ALL' || activeSection === 'TIMELINE'" class="bg-white rounded-3xl border border-gray-200/80 shadow-2xs overflow-hidden">
        <div
          @click="toggleSection('TIMELINE')"
          class="px-5 py-3.5 bg-[#F8FAFC] flex flex-col lg:flex-row lg:items-center justify-between gap-3 cursor-pointer select-none hover:bg-blue-50/30 transition"
          :class="{ 'border-b border-gray-200': isSectionOpen('TIMELINE') }"
        >
          <div>
            <h4 class="text-xs font-extrabold uppercase tracking-wider text-[#002855] flex items-center gap-2">
              <History class="w-4 h-4 text-[#0067AC]" />
              <span>{{ $l('Level 9 — Activity Timeline & Approval Log', 'Level 9 — Riwayat Aktivitas & Jejak Persetujuan') }}</span>
            </h4>
            <p class="text-[11px] text-gray-500 mt-0.5">
              {{ $l('Ordered from newest to oldest across TNA, budget transfers, programs, classes, and financial vouchers.', 'Diurutkan dari aktivitas terbaru hingga awal pembuatan TNA.') }}
            </p>
          </div>

          <div class="flex flex-wrap items-center gap-1.5 text-[11px]" @click.stop>
            <Filter class="w-3.5 h-3.5 text-gray-400 mr-1" />
            <button
              v-for="opt in [
                { key: 'ALL', label: $l('All Stages', 'Semua Tahap') },
                { key: 'TNA', label: 'TNA' },
                { key: 'BUDGET_TRANSFER', label: $l('Budget Transfers', 'Transfer Anggaran') },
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
            <button
              type="button"
              @click="toggleSection('TIMELINE')"
              class="ml-1 text-gray-400 hover:text-gray-600 cursor-pointer"
            >
              <ChevronDown v-if="isSectionOpen('TIMELINE')" class="w-4 h-4" />
              <ChevronRight v-else class="w-4 h-4" />
            </button>
          </div>
        </div>

        <template v-if="isSectionOpen('TIMELINE')">
        <div class="p-5">
          <div v-if="filteredMilestones.length === 0" class="py-8 text-center text-xs text-gray-400">
            {{ $l('No chronological events match the selected stage filter.', 'Tidak ada riwayat aktivitas pada filter tahapan ini.') }}
          </div>

          <div v-else class="relative pl-6 space-y-3 before:content-[''] before:absolute before:left-2.5 before:top-2 before:bottom-2 before:w-0.5 before:bg-gray-200">
            <div
              v-for="(item, idx) in paginatedMilestones"
              :key="`${item.stage}-${item.code}-${idx}`"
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
                <span class="font-mono text-[11px] text-gray-500 flex items-center gap-1">
                  <Clock class="w-3 h-3 text-gray-400" />
                  {{ formatDateTime(item.timestamp) }}
                </span>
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
        </div>

        <TablePagination
          :total-items="filteredMilestones.length"
          v-model:page="timelinePage"
          v-model:per-page="timelinePerPage"
        />
        </template>
      </div>
    </template>
  </div>
</template>
