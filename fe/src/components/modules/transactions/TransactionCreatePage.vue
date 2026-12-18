<script setup>
import { ref, computed, watch, onMounted } from 'vue'
import {
  Receipt,
  Scale,
  Paperclip,
  FileUp,
  CheckCircle2,
  AlertCircle,
  Wallet,
  Users,
  Layers,
  Plus,
  Trash2,
  ShieldCheck,
  Clock,
  Download,
  X,
  Send,
  Save,
  Edit3,
  Building2,
  AlertTriangle,
  History,
  CheckSquare
} from 'lucide-vue-next'
import apiClient from '@/api/client'
import AppSearchableSelect from '@/components/AppSearchableSelect.vue'
import AppNumberInput from '@/components/AppNumberInput.vue'
import SubpageHeader from '@/components/SubpageHeader.vue'
import { useI18n } from '@/i18n'

const { l, locale } = useI18n()

const props = defineProps({
  editTransactionId: {
    type: [Number, String],
    default: null
  },
  initialSuccessMessage: {
    type: String,
    default: ''
  }
})

const emit = defineEmits(['back', 'created', 'saved-draft', 'open-edit'])

const isEditMode = computed(() => Boolean(props.editTransactionId))
const loadingPrograms = ref(false)
const loadingClaimable = ref(false)
const submitting = ref(false)
const errorMessage = ref('')
const successMessage = ref(props.initialSuccessMessage || '')
const showSubmitConfirmModal = ref(false)

const programs = ref([])
const claimable = ref(null)
const flowSteps = ref([])
const loadedTransaction = ref(null)
let isHydratingEdit = false

// Scope & Pickers
const formMode = ref('PAYMENT_FORM') // 'PAYMENT_FORM' | 'MULTI_TERMIN'
const claimScope = ref('BULKY') // 'BULKY' | 'EMPLOYEE'
const selectedProgramId = ref(null)
const selectedFormClassId = ref(null)
const selectedClassId = ref('ALL') // 'ALL' or specific training_class_id
const selectedEnrollmentIds = ref([]) // Ordered array of class_enrollment_id for multi-employee claim
const employeePickerId = ref(null)
const description = ref('')

// Master Bank Lookups & Role Scoping
const vendors = ref([])
const karyawansBank = ref([])
const isAdminAll = ref(true)
const picScoped = ref(false)
const showAllMasterVendors = ref(false)
const paymentFormLines = ref([])
const activeFormLineIndex = ref(0)

function createEmptyPaymentFormLine(defaultBudgetKey = null) {
  return {
    id: `${Date.now()}_${Math.random().toString(36).slice(2, 8)}`,
    payee_type: null, // User chooses: 'VENDOR' | 'PARTICIPANT'
    vendor_id: null, // stores vendor_key (e.g. 'fac:5' or 'tbd:...')
    participant_nik: null,
    split_mode: false,
    split_equal: true,
    selected_participants: [], // [{ class_enrollment_id, nik, participant_name, nik_or_acc_no, acc_name, bank_name, amount }]
    budget_key: defaultBudgetKey,
    term_label: 'Pembayaran',
    include_tax: false,
    amount_manual_touched: false,
    amount: 0,
    dpp_amount: 0,
    dpp_touched: false,
    ppn_amount: 0,
    pph_amount: 0,
    total_transfer: 0,
    account_number: '',
    account_name: '',
    bank_name: '',
    invoice_number: '',
    notes: '',
    file: null,
    file_name: '',
    existing_file_path: '',
    existing_file_name: ''
  }
}

function addPaymentFormLine() {
  paymentFormLines.value.push(createEmptyPaymentFormLine(null))
  activeFormLineIndex.value = paymentFormLines.value.length - 1
}

function removePaymentFormLine(idx) {
  if (paymentFormLines.value.length <= 1) {
    paymentFormLines.value = [createEmptyPaymentFormLine(null)]
    activeFormLineIndex.value = 0
    return
  }
  paymentFormLines.value.splice(idx, 1)
  if (activeFormLineIndex.value >= paymentFormLines.value.length) {
    activeFormLineIndex.value = paymentFormLines.value.length - 1
  }
}

function applyAutoAmount(line, suggestedAmount) {
  const amt = Math.max(0, Number(suggestedAmount || 0))
  line.amount = amt
  if (!line.include_tax || !line.dpp_touched) {
    line.dpp_amount = amt
  }
  recalcLineTax(line)
  if (line.payee_type === 'PARTICIPANT' && line.split_mode && line.split_equal) {
    distributeEqually(line)
  }
}

function onFormAmountInput(line, val) {
  line.amount_manual_touched = true
  line.amount = Number(val || 0)
  if (!line.include_tax || !line.dpp_touched) {
    line.dpp_amount = line.amount
  }
  recalcLineTax(line)
  if (line.payee_type === 'PARTICIPANT' && line.split_mode && line.split_equal) {
    distributeEqually(line)
  }
}

function onFormDppInput(line, val) {
  line.dpp_touched = true
  line.dpp_amount = Number(val || 0)
  recalcLineTax(line)
}

function onToggleIncludeTax(line, checked) {
  line.include_tax = Boolean(checked)
  if (!line.include_tax) {
    line.dpp_touched = false
    line.dpp_amount = Number(line.amount || 0)
    line.ppn_amount = 0
    line.pph_amount = 0
  } else if (!line.dpp_touched) {
    line.dpp_amount = Number(line.amount || 0)
  }
  recalcLineTax(line)
}

function recalcLineTax(line) {
  if (!line.include_tax) {
    const amt = Math.max(0, Number(line.amount || 0))
    line.dpp_amount = amt
    line.total_transfer = amt
    return
  }
  const dpp = Number(line.dpp_amount || 0)
  const ppn = Number(line.ppn_amount || 0)
  const pph = Number(line.pph_amount || 0)
  line.total_transfer = Math.max(0, dpp + ppn - pph)
}

function findVendorByKey(vendorKey) {
  if (!vendorKey) return null
  const pv = (claimable.value?.program_vendors || []).find(v => v.vendor_key === vendorKey)
  if (pv) return pv
  if (String(vendorKey).startsWith('fac:')) {
    const fid = Number(String(vendorKey).slice(4))
    const mv = vendors.value.find(v => Number(v.id) === fid)
    if (mv) {
      return {
        vendor_key: `fac:${mv.id}`,
        facilitator_id: mv.id,
        code: mv.code,
        name: mv.name,
        bank_name: mv.bank_name,
        account_number: mv.account_number,
        account_name: mv.account_name,
        budgets: {}
      }
    }
  }
  return null
}

function refreshLineAutoAmount(line) {
  if (!line?.budget_key || line.amount_manual_touched) return
  const matched = computeLineBudgetRow(line)
  if (matched) {
    applyAutoAmount(line, Math.max(0, Number(matched.sisa_budget || 0)))
  }
}

function onPayeeTypePicked(line, type) {
  line.payee_type = type
  if (type === 'VENDOR') {
    line.split_mode = false
  }
  line.amount_manual_touched = false
  if (line.budget_key) {
    refreshLineAutoAmount(line)
  }
}

function onComponentPicked(line, budgetKey) {
  line.budget_key = budgetKey
  line.amount_manual_touched = false
  refreshLineAutoAmount(line)
}

function onVendorPicked(line, vendorKey) {
  line.vendor_id = vendorKey
  const v = findVendorByKey(vendorKey)
  if (v) {
    line.account_number = v.account_number || ''
    line.account_name = v.account_name || (v.is_tbd ? '' : v.name) || ''
    line.bank_name = v.bank_name || ''
  }
  if (line.budget_key && !line.amount_manual_touched) {
    refreshLineAutoAmount(line)
  }
}

function onSingleParticipantPicked(line, nikVal) {
  line.participant_nik = nikVal
  const foundEnr = classScopedEnrollments.value.find(e => e.nik === nikVal)
  const kar = karyawansBank.value.find(k => k.nik === nikVal)
  line.account_number = kar?.account_number || nikVal || ''
  line.account_name = kar?.account_name || kar?.nama || foundEnr?.participant_name || ''
  line.bank_name = kar?.bank_name || ''
  if (line.budget_key && !line.amount_manual_touched) {
    refreshLineAutoAmount(line)
  }
}

function toggleParticipantInSplit(line, emp) {
  const idx = line.selected_participants.findIndex(p => p.nik === emp.nik && Number(p.class_enrollment_id || 0) === Number(emp.class_enrollment_id || 0))
  if (idx >= 0) {
    line.selected_participants.splice(idx, 1)
  } else {
    const kar = karyawansBank.value.find(k => k.nik === emp.nik)
    line.selected_participants.push({
      class_enrollment_id: emp.class_enrollment_id || null,
      nik: emp.nik || '',
      participant_name: emp.participant_name || kar?.nama || '',
      nik_or_acc_no: kar?.account_number || emp.nik || '',
      acc_name: kar?.account_name || kar?.nama || emp.participant_name || '',
      bank_name: kar?.bank_name || '',
      amount: 0
    })
  }
  if (line.budget_key && !line.amount_manual_touched) {
    refreshLineAutoAmount(line)
  } else if (line.split_equal) {
    distributeEqually(line)
  } else {
    syncAmountFromSplitRows(line)
  }
}

function selectAllClassParticipantsForSplit(line) {
  line.selected_participants = classScopedEnrollments.value.map((emp) => {
    const kar = karyawansBank.value.find(k => k.nik === emp.nik)
    return {
      class_enrollment_id: emp.class_enrollment_id || null,
      nik: emp.nik || '',
      participant_name: emp.participant_name || kar?.nama || '',
      nik_or_acc_no: kar?.account_number || emp.nik || '',
      acc_name: kar?.account_name || kar?.nama || emp.participant_name || '',
      bank_name: kar?.bank_name || '',
      amount: 0
    }
  })
  if (line.budget_key && !line.amount_manual_touched) {
    refreshLineAutoAmount(line)
  } else if (line.split_equal) {
    distributeEqually(line)
  }
}

function isParticipantChecked(line, emp) {
  return line.selected_participants.some(p => p.nik === emp.nik && Number(p.class_enrollment_id || 0) === Number(emp.class_enrollment_id || 0))
}

function distributeEqually(line) {
  const count = line.selected_participants.length
  if (count === 0) return
  const total = Number(line.amount || 0)
  const each = Math.floor(total / count)
  let rem = total - each * count
  line.selected_participants.forEach((p, idx) => {
    p.amount = each + (idx === 0 ? rem : 0)
  })
}

function syncAmountFromSplitRows(line) {
  const sum = line.selected_participants.reduce((acc, p) => acc + Number(p.amount || 0), 0)
  line.amount = sum
  if (!line.dpp_touched) {
    line.dpp_amount = sum
  }
  recalcLineTax(line)
}

function getSplitParticipantBudgetInfo(line, sp) {
  if (!line?.budget_key) {
    return { hasComponent: false, budget: 0, claimed: 0, remaining: 0, over: false }
  }
  const enr = classScopedEnrollments.value.find(
    e => Number(e.class_enrollment_id || 0) === Number(sp.class_enrollment_id || 0) || e.nik === sp.nik
  )
  const item = (enr?.items || []).find(it => it.key === line.budget_key)
  const budget = Number(item?.base_budget || 0)
  const claimed = Number(item?.total_claimed || 0)
  const remaining = budget - claimed
  const currentAmt = Number(sp.amount || 0)
  return {
    hasComponent: true,
    budget,
    claimed,
    remaining,
    over: currentAmt > remaining
  }
}

function fillSplitByRemainingBudget(line) {
  if (!line?.budget_key || !line.selected_participants?.length) return
  line.split_equal = false
  line.selected_participants.forEach((sp) => {
    const info = getSplitParticipantBudgetInfo(line, sp)
    sp.amount = Math.max(0, info.remaining)
  })
  line.amount_manual_touched = true
  syncAmountFromSplitRows(line)
}

function onFormLineFileSelected(e, line) {
  const f = e.target?.files?.[0]
  if (f) {
    line.file = f
    line.file_name = f.name
    errorMessage.value = ''
  }
}

// Termins keyed by terminKey(budget_key, class_enrollment_id): { [tKey]: [{ id, term_label, amount, notes, file, file_name }] }
const terminsByKey = ref({})

const termLabelPresets = [
  'DP (Down Payment)',
  'Termin 1',
  'Termin 2',
  'Termin 3',
  'Pelunasan (Full Payment)',
  'Reimburse',
  'Pembayaran Penuh'
]

function terminKey(budgetKey, enrollmentId = null) {
  if (claimScope.value === 'EMPLOYEE' && enrollmentId) {
    return `emp::${enrollmentId}::${budgetKey}`
  }
  return String(budgetKey)
}

function formatRupiah(num) {
  return new Intl.NumberFormat('id-ID', {
    style: 'currency',
    currency: 'IDR',
    maximumFractionDigits: 0
  }).format(Number(num || 0))
}

function formatVarianceRupiah(variance) {
  const val = Number(variance || 0)
  if (val < 0) {
    return `(${formatRupiah(Math.abs(val))})`
  }
  return formatRupiah(val)
}

function labelForItem(item) {
  return locale.value === 'en' ? (item.label_en || item.key) : (item.label_id || item.key)
}

function createEmptyTermin(defaultLabel = 'DP (Down Payment)') {
  return {
    id: `${Date.now()}_${Math.random().toString(36).slice(2, 8)}`,
    term_label: defaultLabel,
    amount: 0,
    notes: '',
    file: null,
    file_name: '',
    existing_file_path: '',
    existing_file_name: ''
  }
}

function ensureTerminRowsForActiveLines() {
  const nextMap = {}
  const syncRow = (row, enrollId = null) => {
    const tKey = terminKey(row.key, enrollId)
    if (Array.isArray(terminsByKey.value[tKey]) && terminsByKey.value[tKey].length > 0) {
      nextMap[tKey] = terminsByKey.value[tKey]
    } else {
      const hasPrev = Array.isArray(row.previous_termins) && row.previous_termins.length > 0
      nextMap[tKey] = [createEmptyTermin(hasPrev ? 'Pelunasan (Full Payment)' : 'DP (Down Payment)')]
    }
  }

  if (claimScope.value === 'BULKY') {
    activeBudgetLines.value.forEach(row => syncRow(row, null))
  } else {
    selectedEnrollmentObjects.value.forEach((emp) => {
      ;(emp.items || []).forEach(row => syncRow(row, emp.class_enrollment_id))
    })
  }
  terminsByKey.value = nextMap
}

function addTerminRow(budgetKey, enrollmentId = null) {
  const tKey = terminKey(budgetKey, enrollmentId)
  const current = terminsByKey.value[tKey] || []
  const nextLabel = current.length === 0
    ? 'DP (Down Payment)'
    : current.length === 1
      ? 'Pelunasan (Full Payment)'
      : `Termin ${current.length + 1}`
  terminsByKey.value[tKey] = [...current, createEmptyTermin(nextLabel)]
}

function removeTerminRow(budgetKey, idx, enrollmentId = null) {
  const tKey = terminKey(budgetKey, enrollmentId)
  const current = terminsByKey.value[tKey] || []
  if (current.length <= 1) {
    terminsByKey.value[tKey] = [createEmptyTermin('DP (Down Payment)')]
    return
  }
  current.splice(idx, 1)
}

function rowTerminTotal(budgetKey, enrollmentId = null) {
  const tKey = terminKey(budgetKey, enrollmentId)
  return (terminsByKey.value[tKey] || []).reduce((sum, t) => sum + Number(t.amount || 0), 0)
}

function rowLiveRemaining(row, enrollmentId = null) {
  const base = Number(row.base_budget || 0)
  const claimed = Number(row.total_claimed || 0)
  const inputTotal = rowTerminTotal(row.key, enrollmentId)
  return base - claimed - inputTotal
}

function employeeInputTotal(emp) {
  return (emp?.items || []).reduce((sum, row) => sum + rowTerminTotal(row.key, emp.class_enrollment_id), 0)
}

function fillRemainingOnTermin(row, termin, enrollmentId = null) {
  const tKey = terminKey(row.key, enrollmentId)
  const otherTotal = (terminsByKey.value[tKey] || [])
    .filter(t => t.id !== termin.id)
    .reduce((sum, t) => sum + Number(t.amount || 0), 0)
  const rem = Number(row.base_budget || 0) - Number(row.total_claimed || 0) - otherTotal
  termin.amount = Math.max(0, rem)
}

function onTerminFileSelected(e, termin) {
  const f = e.target?.files?.[0]
  if (f) {
    termin.file = f
    termin.file_name = f.name
    errorMessage.value = ''
  }
}

function clearTerminFile(termin) {
  termin.file = null
  termin.file_name = ''
  termin.existing_file_path = ''
  termin.existing_file_name = ''
}

async function downloadPrevReceipt(prev) {
  if (!prev?.transaction_id) return
  try {
    const res = await apiClient.get(`/transactions/${prev.transaction_id}/receipt`, {
      params: { line_index: prev.line_index },
      responseType: 'blob'
    })
    const blob = new Blob([res.data], { type: res.headers['content-type'] || 'application/octet-stream' })
    const url = window.URL.createObjectURL(blob)
    const link = document.createElement('a')
    link.href = url
    link.setAttribute('download', prev.receipt_file_name || `${prev.trx_number}_bukti`)
    document.body.appendChild(link)
    link.click()
    link.parentNode.removeChild(link)
    window.URL.revokeObjectURL(url)
  } catch (err) {
    errorMessage.value = err.response?.data?.message || l('Failed to download proof file.', 'Gagal mengunduh berkas bukti.')
  }
}

async function loadPrograms() {
  loadingPrograms.value = true
  errorMessage.value = ''
  try {
    const reqs = [apiClient.get('/transactions/claimable')]
    if (isEditMode.value && props.editTransactionId) {
      reqs.push(apiClient.get(`/transactions/${props.editTransactionId}`))
    }
    const [resClaim, resEdit] = await Promise.all(reqs)
    programs.value = resClaim.data?.programs || []
    flowSteps.value = resClaim.data?.flow_steps || []
    vendors.value = resClaim.data?.vendors || []
    karyawansBank.value = resClaim.data?.karyawans_bank || []
    isAdminAll.value = resClaim.data?.is_admin_all !== false
    picScoped.value = !!resClaim.data?.pic_scoped

    if (isEditMode.value && resEdit?.data?.transaction) {
      await hydrateEditTransaction(resEdit.data.transaction)
    } else if (selectedProgramId.value) {
      await loadProgramClaimable(selectedProgramId.value)
    } else if (paymentFormLines.value.length === 0) {
      paymentFormLines.value = [createEmptyPaymentFormLine(null)]
    }
  } catch (err) {
    errorMessage.value = err.response?.data?.message || l('Failed to load programs.', 'Gagal memuat daftar program.')
  } finally {
    loadingPrograms.value = false
  }
}

async function hydrateEditTransaction(trx) {
  isHydratingEdit = true
  try {
    loadedTransaction.value = trx
    claimScope.value = trx.claim_scope === 'EMPLOYEE' ? 'EMPLOYEE' : 'BULKY'
    selectedProgramId.value = trx.training_program_id
    selectedFormClassId.value = trx.training_class_id || null
    description.value = trx.description || ''

    await loadProgramClaimable(trx.training_program_id, { preserveSelection: true, classId: trx.training_class_id })

    const mappedLines = (trx.claim_lines || []).map((cl) => {
      const pType = cl.payee_type || (trx.claim_scope === 'EMPLOYEE' || cl.class_enrollment_id ? 'PARTICIPANT' : 'VENDOR')
      return {
        id: `${Date.now()}_${Math.random().toString(36).slice(2, 8)}`,
        payee_type: pType,
        vendor_id: null,
        participant_nik: cl.split_participants?.[0]?.nik || cl.participant_nik || null,
        split_mode: Array.isArray(cl.split_participants) && cl.split_participants.length > 1,
        split_equal: false,
        selected_participants: Array.isArray(cl.split_participants) ? cl.split_participants.map(sp => ({ ...sp })) : [],
        budget_key: cl.budget_key || null,
        term_label: cl.term_label || 'Pembayaran',
        include_tax: Boolean(Number(cl.ppn_amount || 0) > 0 || Number(cl.pph_amount || 0) > 0 || (cl.dpp_amount !== undefined && Number(cl.dpp_amount) !== Number(cl.claim_amount))),
        amount_manual_touched: true,
        amount: Number(cl.claim_amount || 0),
        dpp_amount: Number(cl.dpp_amount ?? cl.claim_amount ?? 0),
        dpp_touched: true,
        ppn_amount: Number(cl.ppn_amount || 0),
        pph_amount: Number(cl.pph_amount || 0),
        total_transfer: Number(cl.total_transfer ?? cl.claim_amount ?? 0),
        account_number: cl.nik_or_acc_no || '',
        account_name: cl.acc_name || '',
        bank_name: cl.bank_name || '',
        invoice_number: cl.invoice_number || '',
        notes: cl.notes || '',
        file: null,
        file_name: cl.receipt_file_name || (cl.receipt_file_path ? String(cl.receipt_file_path).split('/').pop() : ''),
        existing_file_path: cl.receipt_file_path || '',
        existing_file_name: cl.receipt_file_name || ''
      }
    })
    formMode.value = 'PAYMENT_FORM'
    paymentFormLines.value = mappedLines.length > 0 ? mappedLines : [createEmptyPaymentFormLine(null)]

    const mapped = {}
    const enrollOrder = []
    ;(trx.claim_lines || []).forEach((cl) => {
      const k = cl.budget_key
      if (!k) return
      const lineEnrollId = claimScope.value === 'EMPLOYEE'
        ? Number(cl.class_enrollment_id || trx.class_enrollment_id || 0)
        : null
      if (claimScope.value === 'EMPLOYEE' && lineEnrollId && !enrollOrder.includes(lineEnrollId)) {
        enrollOrder.push(lineEnrollId)
      }
      const tKey = terminKey(k, lineEnrollId)
      if (!mapped[tKey]) mapped[tKey] = []
      mapped[tKey].push({
        id: `${Date.now()}_${Math.random().toString(36).slice(2, 8)}`,
        term_label: cl.term_label || 'Pembayaran',
        amount: Number(cl.claim_amount || 0),
        notes: cl.notes || '',
        file: null,
        file_name: cl.receipt_file_name || (cl.receipt_file_path ? String(cl.receipt_file_path).split('/').pop() : ''),
        existing_file_path: cl.receipt_file_path || '',
        existing_file_name: cl.receipt_file_name || ''
      })
    })

    if (claimScope.value === 'EMPLOYEE') {
      selectedClassId.value = 'ALL'
      if (enrollOrder.length > 0) {
        selectedEnrollmentIds.value = enrollOrder
      } else if (trx.class_enrollment_id) {
        selectedEnrollmentIds.value = [Number(trx.class_enrollment_id)]
      } else {
        selectedEnrollmentIds.value = []
      }
    }

    terminsByKey.value = mapped
    ensureTerminRowsForActiveLines()
  } finally {
    isHydratingEdit = false
  }
}

async function loadProgramClaimable(programId, options = {}) {
  if (!programId) {
    claimable.value = null
    return
  }
  loadingClaimable.value = true
  errorMessage.value = ''
  if (!options.preserveSelection) {
    terminsByKey.value = {}
    selectedClassId.value = 'ALL'
    selectedEnrollmentIds.value = []
    employeePickerId.value = null
  }

  try {
    const params = { program_id: programId }
    if (options.classId || selectedFormClassId.value) {
      params.class_id = options.classId || selectedFormClassId.value
    }
    if (isEditMode.value && props.editTransactionId) {
      params.exclude_transaction_id = props.editTransactionId
    }
    const { data } = await apiClient.get('/transactions/claimable', { params })
    claimable.value = data.claimable || null
    if (Array.isArray(data.flow_steps)) {
      flowSteps.value = data.flow_steps
    }
    if (Array.isArray(data.vendors)) {
      vendors.value = data.vendors
    }
    if (Array.isArray(data.karyawans_bank)) {
      karyawansBank.value = data.karyawans_bank
    }

    if (!options.preserveSelection) {
      selectedFormClassId.value = null
      paymentFormLines.value = [createEmptyPaymentFormLine(null)]
    }

    if (!options.preserveSelection) {
      selectedEnrollmentIds.value = []
      ensureTerminRowsForActiveLines()
    }
  } catch (err) {
    errorMessage.value = err.response?.data?.message || l('Failed to load budget ceiling details.', 'Gagal memuat rincian pagu anggaran.')
  } finally {
    loadingClaimable.value = false
  }
}

onMounted(() => {
  loadPrograms()
})

watch(selectedProgramId, (newId) => {
  if (isHydratingEdit) return
  if (newId) {
    loadProgramClaimable(newId)
  }
})

watch(claimScope, () => {
  if (isHydratingEdit) return
  terminsByKey.value = {}
  errorMessage.value = ''
  if (claimScope.value === 'EMPLOYEE' && selectedEnrollmentIds.value.length === 0 && allProgramEnrollments.value.length > 0) {
    const firstWithItems = allProgramEnrollments.value.find(e => e.items?.length > 0) || allProgramEnrollments.value[0]
    if (firstWithItems?.class_enrollment_id) {
      selectedEnrollmentIds.value = [Number(firstWithItems.class_enrollment_id)]
    }
  }
  ensureTerminRowsForActiveLines()
})

watch(employeePickerId, (newVal) => {
  if (!newVal || isHydratingEdit) return
  addEmployee(newVal)
  employeePickerId.value = null
})

function addEmployee(enrollId) {
  const numId = Number(enrollId)
  if (!numId || selectedEnrollmentIds.value.includes(numId)) return
  selectedEnrollmentIds.value = [...selectedEnrollmentIds.value, numId]
  ensureTerminRowsForActiveLines()
}

function removeEmployee(enrollId) {
  const numId = Number(enrollId)
  selectedEnrollmentIds.value = selectedEnrollmentIds.value.filter(id => id !== numId)
  ensureTerminRowsForActiveLines()
}

function addAllRemainingEmployees() {
  const toAdd = filteredAvailableEnrollments.value
    .filter(e => (e.items?.length || 0) > 0)
    .map(e => Number(e.class_enrollment_id))
  const fallbackAdd = toAdd.length > 0
    ? toAdd
    : filteredAvailableEnrollments.value.map(e => Number(e.class_enrollment_id))
  if (fallbackAdd.length === 0) return
  selectedEnrollmentIds.value = [...selectedEnrollmentIds.value, ...fallbackAdd]
  ensureTerminRowsForActiveLines()
}

const programOptions = computed(() =>
  programs.value.map(p => ({
    value: p.id,
    label: `${p.program_code} — ${p.title}`,
    subLabel: `${l('Total Budget:', 'Total RAB:')} ${formatRupiah(p.total_budget)} • ${p.classes_count || 0} Class`
  }))
)

const classFilterOptions = computed(() => [
  {
    value: 'ALL',
    label: l('All Class Batches in Program', 'Semua Batch Kelas di Program Ini'),
    subLabel: `${allProgramEnrollments.value.length} ${l('Total Participants', 'Total Peserta')}`
  },
  ...(claimable.value?.employee_classes || []).map(c => ({
    value: c.id,
    label: `${c.class_code} — ${c.batch_name}`,
    subLabel: `${c.enrollments?.length || 0} ${l('Enrolled', 'Peserta')}`
  }))
])

const allProgramEnrollments = computed(() => {
  const list = []
  ;(claimable.value?.employee_classes || []).forEach((cls) => {
    ;(cls.enrollments || []).forEach((enr) => {
      list.push({
        ...enr,
        _classId: cls.id,
        _classCode: cls.class_code,
        _batchName: cls.batch_name
      })
    })
  })
  return list
})

const enrollmentMapById = computed(() => {
  const map = new Map()
  allProgramEnrollments.value.forEach((enr) => {
    map.set(Number(enr.class_enrollment_id), enr)
  })
  return map
})

const selectedEnrollmentObjects = computed(() =>
  selectedEnrollmentIds.value
    .map(id => enrollmentMapById.value.get(Number(id)))
    .filter(Boolean)
)

const filteredAvailableEnrollments = computed(() =>
  allProgramEnrollments.value.filter((enr) => {
    const notSelected = !selectedEnrollmentIds.value.includes(Number(enr.class_enrollment_id))
    const matchesClass = selectedClassId.value === 'ALL' || Number(enr._classId) === Number(selectedClassId.value)
    return notSelected && matchesClass
  })
)

const enrollmentPickerOptions = computed(() =>
  filteredAvailableEnrollments.value.map(e => ({
    value: e.class_enrollment_id,
    label: `${e.participant_name} (${e.nik || '-'})`,
    subLabel: `${e._classCode} • ${e.position || '-'} • ${l('Balance:', 'Sisa:')} ${formatVarianceRupiah(e.total_remaining)}`
  }))
)

const activeBudgetLines = computed(() => {
  if (!claimable.value) return []
  if (claimScope.value === 'BULKY') {
    return (claimable.value.bulky_claims || []).filter(
      item => Number(item.base_budget) > 0 || Number(item.total_claimed) > 0
    )
  }
  return selectedEnrollmentObjects.value.flatMap(emp =>
    (emp.items || []).map(item => ({ ...item, _enrollId: emp.class_enrollment_id }))
  )
})

watch(activeBudgetLines, () => {
  ensureTerminRowsForActiveLines()
}, { immediate: true })

const activeTerminEntries = computed(() => {
  const entries = []
  if (claimScope.value === 'BULKY') {
    activeBudgetLines.value.forEach((row) => {
      const tKey = terminKey(row.key, null)
      ;(terminsByKey.value[tKey] || []).forEach((t, idx) => {
        if (Number(t.amount || 0) > 0) {
          entries.push({ row, enroll: null, tKey, termin: t, idx })
        }
      })
    })
  } else {
    selectedEnrollmentObjects.value.forEach((emp) => {
      ;(emp.items || []).forEach((row) => {
        const tKey = terminKey(row.key, emp.class_enrollment_id)
        ;(terminsByKey.value[tKey] || []).forEach((t, idx) => {
          if (Number(t.amount || 0) > 0) {
            entries.push({ row, enroll: emp, tKey, termin: t, idx })
          }
        })
      })
    })
  }
  return entries
})

const totalSubmissionAmount = computed(() =>
  activeTerminEntries.value.reduce((acc, e) => acc + Number(e.termin.amount || 0), 0)
)

const hasExceededLine = computed(() => {
  if (claimScope.value === 'BULKY') {
    return activeBudgetLines.value.some(row => rowTerminTotal(row.key, null) > 0 && rowLiveRemaining(row, null) < 0)
  }
  return selectedEnrollmentObjects.value.some(emp =>
    (emp.items || []).some(row => rowTerminTotal(row.key, emp.class_enrollment_id) > 0 && rowLiveRemaining(row, emp.class_enrollment_id) < 0)
  )
})

function validateFormBeforeSave() {
  errorMessage.value = ''
  successMessage.value = ''

  if (!selectedProgramId.value) {
    errorMessage.value = l('Please select a Training Program first.', 'Silakan pilih Program Pelatihan terlebih dahulu.')
    window.scrollTo({ top: 0, behavior: 'smooth' })
    return false
  }

  if (claimScope.value === 'EMPLOYEE' && selectedEnrollmentObjects.value.length === 0) {
    errorMessage.value = l('Please add at least one Employee first.', 'Silakan tambahkan minimal 1 Karyawan peserta kelas terlebih dahulu.')
    window.scrollTo({ top: 0, behavior: 'smooth' })
    return false
  }

  if (activeTerminEntries.value.length === 0) {
    errorMessage.value = l('Please enter an amount (> Rp 0) on at least one payment termin.', 'Masukkan nominal pembayaran/klaim (> Rp 0) minimal pada 1 termin anggaran.')
    window.scrollTo({ top: 0, behavior: 'smooth' })
    return false
  }

  // Every termin with amount > 0 must have Notes & Proof File (new or already saved)
  for (const { row, enroll, termin } of activeTerminEntries.value) {
    const empPrefix = enroll ? `${enroll.participant_name} • ` : ''
    const compName = `${empPrefix}${labelForItem(row)}`
    const termName = termin.term_label || 'Termin'
    if (!termin.notes?.trim()) {
      errorMessage.value = l(
        `Notes/remarks are required for ${compName} (${termName}).`,
        `Keterangan wajib diisi untuk ${compName} (${termName}).`
      )
      window.scrollTo({ top: 0, behavior: 'smooth' })
      return false
    }
    if (!termin.file && !termin.existing_file_path) {
      errorMessage.value = l(
        `Proof file upload is required for ${compName} (${termName}).`,
        `Upload file bukti wajib dilampirkan untuk ${compName} (${termName}).`
      )
      window.scrollTo({ top: 0, behavior: 'smooth' })
      return false
    }
  }

  return true
}

function handleRequestApprovalConfirm() {
  const ok = formMode.value === 'PAYMENT_FORM' ? validatePaymentFormBeforeSave() : validateFormBeforeSave()
  if (!ok) return
  showSubmitConfirmModal.value = true
}

const formClassOptions = computed(() =>
  (claimable.value?.classes || []).map(c => ({
    value: c.id,
    label: `${c.class_code} — ${c.batch_name}`,
    subLabel: `${c.pic_name ? 'PIC: ' + c.pic_name : ''} (${c.status || 'SCHEDULED'})`
  }))
)

const selectedFormClassObj = computed(() =>
  (claimable.value?.classes || []).find(c => Number(c.id) === Number(selectedFormClassId.value)) || null
)

const classScopedEnrollments = computed(() => {
  const all = allProgramEnrollments.value
  if (selectedFormClassId.value) {
    const inCls = all.filter(e => Number(e._classId) === Number(selectedFormClassId.value))
    if (inCls.length > 0) return inCls
  }
  return all
})

const programVendors = computed(() => claimable.value?.program_vendors || [])

const hasOnlyTbdOrNoVendor = computed(() =>
  programVendors.value.length === 0 || programVendors.value.every(v => v.is_tbd)
)

const vendorSelectOptions = computed(() => {
  if (!claimable.value) return []
  const list = showAllMasterVendors.value && hasOnlyTbdOrNoVendor.value
    ? vendors.value.map(v => ({
        value: `fac:${v.id}`,
        label: `${v.name} (${v.code || v.type || 'Vendor'})`,
        subLabel: v.account_number ? `${v.bank_name || ''} ${v.account_number} • ${v.account_name || ''}` : l('No bank account yet', 'Belum ada no. rekening')
      }))
    : programVendors.value.map(v => ({
        value: v.vendor_key,
        label: v.is_tbd ? v.name : `${v.name} (${v.code || v.type || 'Vendor'})`,
        subLabel: v.account_number
          ? `${v.bank_name || ''} ${v.account_number} • ${v.account_name || ''} ${v.total > 0 ? '• Budget: ' + formatRupiah(v.total) : ''}`
          : (v.total > 0 ? `Program Budget: ${formatRupiah(v.total)}` : l('Configured on Program Budget', 'Dari Budget Program'))
      }))
  return list
})

function isParticipantPresent(emp) {
  return Number(emp?.attendance_percentage || 0) > 0 || Number(emp?.hadir_count || 0) > 0
}

function formatAttendanceTag(emp) {
  if (isParticipantPresent(emp)) return l('Present', 'Hadir')
  return l('Not Present Yet', 'Belum Hadir')
}

const participantSelectOptions = computed(() => {
  const clsList = classScopedEnrollments.value
  const mapSeen = new Set()
  const opts = []
  clsList.forEach((e) => {
    if (!e.nik || mapSeen.has(e.nik)) return
    mapSeen.add(e.nik)
    const kar = karyawansBank.value.find(k => k.nik === e.nik)
    const present = isParticipantPresent(e)
    const bankOrPos = kar?.account_number ? `${kar.bank_name || ''} ${kar.account_number}` : (e.position || '-')
    opts.push({
      value: e.nik,
      label: `${e.participant_name} (${e.nik})`,
      subLabel: bankOrPos,
      badge: formatAttendanceTag(e),
      badgeClass: present
        ? 'bg-emerald-50 text-emerald-700 border border-emerald-200'
        : 'bg-rose-100 text-rose-700 border border-rose-300'
    })
  })
  return opts
})

function buildBudgetComparisonRowsForLine(line, scopeBySelection = true) {
  if (!claimable.value) {
    return {
      rows: [],
      allByKey: {},
      totals: { budget: 0, realization: 0, sisa_budget: 0, status: 'On Budget' },
      badge: l('Total Program (RAB)', 'Total Program (RAB)')
    }
  }

  const schemaRows = claimable.value.bulky_claims || []

  if (line?.payee_type === 'VENDOR') {
    const pickedVendor = scopeBySelection ? findVendorByKey(line.vendor_id) : null
    const hasVendorSpecific = scopeBySelection && pickedVendor && !pickedVendor.is_tbd && pickedVendor.budgets && Object.values(pickedVendor.budgets).some(v => Number(v || 0) > 0)
    const allByKey = {}
    const rows = []
    let tBud = 0
    let tReal = 0

    schemaRows.forEach((col) => {
      const budget = hasVendorSpecific ? Number(pickedVendor.budgets[col.key] || 0) : Number(col.base_budget || 0)
      const realization = Number(col.total_claimed || 0)
      const sisa = budget - realization
      const entry = {
        key: col.key,
        label_en: col.label_en,
        label_id: col.label_id,
        budget,
        realization,
        sisa_budget: sisa,
        status: sisa < 0 ? 'Over Budget' : 'On Budget'
      }
      allByKey[col.key] = entry
      if (budget > 0 || realization > 0 || line.budget_key === col.key) {
        rows.push(entry)
        tBud += budget
        tReal += realization
      }
    })

    const tSisa = tBud - tReal
    return {
      rows,
      allByKey,
      totals: { budget: tBud, realization: tReal, sisa_budget: tSisa, status: tSisa < 0 ? 'Over Budget' : 'On Budget' },
      badge: scopeBySelection && pickedVendor && !pickedVendor.is_tbd
        ? `${l('Vendor:', 'Vendor:')} ${pickedVendor.name}`
        : l('Vendor / Company Budget (BULKY)', 'Budget Vendor / Perusahaan (BULKY)')
    }
  }

  if (line?.payee_type === 'PARTICIPANT') {
    const empClasses = claimable.value.employee_classes || []
    const scopedClasses = selectedFormClassId.value
      ? empClasses.filter(c => Number(c.id) === Number(selectedFormClassId.value))
      : empClasses
    const allEnrolls = scopedClasses.flatMap(c => c.enrollments || [])

    let matchingEnrolls = allEnrolls
    let badge = l('All Participants Budget (EMPLOYEE)', 'Budget Semua Peserta (EMPLOYEE)')
    if (scopeBySelection && !line.split_mode && line.participant_nik) {
      matchingEnrolls = allEnrolls.filter(e => e.nik === line.participant_nik)
      const pickedName = matchingEnrolls[0]?.participant_name || line.participant_nik
      badge = `${l('Participant:', 'Peserta:')} ${pickedName}`
    } else if (scopeBySelection && line.split_mode && line.selected_participants?.length > 0) {
      const nikSet = new Set(line.selected_participants.map(p => p.nik).filter(Boolean))
      const idSet = new Set(line.selected_participants.map(p => Number(p.class_enrollment_id || 0)).filter(Boolean))
      matchingEnrolls = allEnrolls.filter(e => idSet.has(Number(e.class_enrollment_id)) || nikSet.has(e.nik))
      badge = `${l('Selected Participants', 'Peserta Terpilih')} (${line.selected_participants.length})`
    }

    const sumsByKey = {}
    matchingEnrolls.forEach((enr) => {
      ;(enr.items || []).forEach((it) => {
        if (!sumsByKey[it.key]) {
          sumsByKey[it.key] = { budget: 0, realization: 0 }
        }
        sumsByKey[it.key].budget += Number(it.base_budget || 0)
        sumsByKey[it.key].realization += Number(it.total_claimed || 0)
      })
    })

    const allByKey = {}
    const rows = []
    let tBud = 0
    let tReal = 0

    schemaRows.forEach((col) => {
      const budget = Number(sumsByKey[col.key]?.budget || 0)
      const realization = Number(sumsByKey[col.key]?.realization || 0)
      const sisa = budget - realization
      const entry = {
        key: col.key,
        label_en: col.label_en,
        label_id: col.label_id,
        budget,
        realization,
        sisa_budget: sisa,
        status: sisa < 0 ? 'Over Budget' : 'On Budget'
      }
      allByKey[col.key] = entry
      if (budget > 0 || realization > 0 || line.budget_key === col.key) {
        rows.push(entry)
        tBud += budget
        tReal += realization
      }
    })

    const tSisa = tBud - tReal
    return {
      rows,
      allByKey,
      totals: { budget: tBud, realization: tReal, sisa_budget: tSisa, status: tSisa < 0 ? 'Over Budget' : 'On Budget' },
      badge
    }
  }

  // Default Total Program RAB (before Payee Type is chosen)
  const allByKey = {}
  ;(claimable.value.overall_rows || []).forEach((r) => {
    allByKey[r.key] = r
  })
  return {
    rows: claimable.value.overall_rows || [],
    allByKey,
    totals: claimable.value.overall_totals || { budget: 0, realization: 0, sisa_budget: 0, status: 'On Budget' },
    badge: l('Total Program (Vendor + Participants)', 'Total Program (Vendor + Peserta)')
  }
}

function computeLineBudgetRow(line) {
  if (!line?.budget_key) return null
  const data = buildBudgetComparisonRowsForLine(line)
  return data.allByKey[line.budget_key] || null
}

const activeFormLine = computed(() =>
  paymentFormLines.value[activeFormLineIndex.value] || paymentFormLines.value[0] || null
)

const displayedOverallData = computed(() =>
  buildBudgetComparisonRowsForLine(activeFormLine.value, false)
)

function applyDraftToBudgetData(base) {
  const draftByKey = {}
  paymentFormLines.value.forEach((l) => {
    if (!l?.budget_key) return
    const amt = Number(l.amount || 0)
    if (amt > 0) {
      draftByKey[l.budget_key] = (draftByKey[l.budget_key] || 0) + amt
    }
  })

  if (Object.keys(draftByKey).length === 0) return base

  const allByKey = {}
  let tBud = 0
  let tReal = 0
  const rows = (base.rows || []).map((r) => {
    const draftAmt = Number(draftByKey[r.key] || 0)
    const budget = Number(r.budget || 0)
    const realization = Number(r.realization || 0) + draftAmt
    const sisa_budget = budget - realization
    const updated = {
      ...r,
      draft_amount: draftAmt,
      realization,
      sisa_budget,
      status: sisa_budget < 0 ? 'Over Budget' : 'On Budget'
    }
    allByKey[r.key] = updated
    tBud += budget
    tReal += realization
    return updated
  })

  Object.keys(base.allByKey || {}).forEach((k) => {
    if (!allByKey[k]) {
      const r = base.allByKey[k]
      const draftAmt = Number(draftByKey[k] || 0)
      const budget = Number(r.budget || 0)
      const realization = Number(r.realization || 0) + draftAmt
      const sisa_budget = budget - realization
      allByKey[k] = {
        ...r,
        draft_amount: draftAmt,
        realization,
        sisa_budget,
        status: sisa_budget < 0 ? 'Over Budget' : 'On Budget'
      }
    }
  })

  const tSisa = tBud - tReal
  return {
    ...base,
    rows,
    allByKey,
    totals: {
      budget: tBud,
      realization: tReal,
      sisa_budget: tSisa,
      status: tSisa < 0 ? 'Over Budget' : 'On Budget'
    }
  }
}

const liveOverallData = computed(() =>
  applyDraftToBudgetData(displayedOverallData.value)
)

const livePicViewData = computed(() =>
  applyDraftToBudgetData(buildBudgetComparisonRowsForLine(activeFormLine.value, true))
)

function getLineInlineBudgetSummary(line) {
  if (!line?.budget_key) return null
  const scoped = applyDraftToBudgetData(buildBudgetComparisonRowsForLine(line, true))
  return scoped.allByKey[line.budget_key] || null
}

const componentSelectOptions = computed(() => {
  const data = buildBudgetComparisonRowsForLine(activeFormLine.value, true)
  return (claimable.value?.bulky_claims || []).map((row) => {
    const comp = data.allByKey[row.key]
    const b = comp ? comp.budget : Number(row.base_budget || 0)
    const s = comp ? comp.sisa_budget : Number(row.remaining_claimable ?? row.remaining ?? 0)
    return {
      value: row.key,
      label: labelForItem(row),
      subLabel: `${l('Budget:', 'Pagu:')} ${formatRupiah(b)} • ${l('Balance:', 'Sisa:')} ${formatVarianceRupiah(s)}`
    }
  })
})

const paymentFormTotalAmount = computed(() =>
  paymentFormLines.value.reduce((acc, line) => acc + Number(line.amount || 0), 0)
)

const effectiveTotalAmount = computed(() =>
  formMode.value === 'PAYMENT_FORM' ? paymentFormTotalAmount.value : totalSubmissionAmount.value
)

const activeSummaryRow = computed(() => {
  const primary = activeFormLine.value
  if (!primary?.budget_key) return null
  return livePicViewData.value.allByKey[primary.budget_key] || null
})

function isLineDuplicate(line) {
  const keys = claimable.value?.existing_check_keys || []
  if (!keys.length) return false
  const clsCode = selectedFormClassObj.value?.class_code || ''
  const compRow = (claimable.value?.bulky_claims || []).find(c => c.key === line.budget_key)
  const compLabel = (compRow?.label_en || compRow?.label_id || line.budget_key || '').toLowerCase()

  const matchesCheckKey = (accVal) => {
    const suffix = `${compLabel}${accVal}`.toLowerCase()
    if (!clsCode) {
      return keys.some(ex => String(ex).toLowerCase().endsWith(suffix))
    }
    const full = `${clsCode}${suffix}`.toLowerCase()
    return keys.some(ex => String(ex).toLowerCase() === full)
  }

  if (line.payee_type === 'PARTICIPANT' && line.split_mode && line.selected_participants.length > 0) {
    return line.selected_participants.some((sp) => {
      const acc = sp.nik_or_acc_no || sp.nik || ''
      return acc ? matchesCheckKey(acc) : false
    })
  }
  const acc = line.account_number || line.participant_nik || ''
  if (!acc) return false
  return matchesCheckKey(acc)
}

function validatePaymentFormBeforeSave() {
  errorMessage.value = ''
  successMessage.value = ''

  if (!selectedProgramId.value) {
    errorMessage.value = l('Please select a Training Program first.', 'Silakan pilih Program Pelatihan terlebih dahulu.')
    window.scrollTo({ top: 0, behavior: 'smooth' })
    return false
  }
  if (paymentFormLines.value.length === 0) {
    errorMessage.value = l('Please add at least one payment line.', 'Minimal harus ada 1 baris pembayaran.')
    return false
  }
  for (let i = 0; i < paymentFormLines.value.length; i++) {
    const line = paymentFormLines.value[i]
    const lineNum = i + 1
    if (!line.payee_type) {
      errorMessage.value = l(`Line #${lineNum}: Please choose Payee Type (Vendor or Participants).`, `Baris #${lineNum}: Silakan pilih Tujuan Pembayaran (Vendor atau Peserta).`)
      window.scrollTo({ top: 0, behavior: 'smooth' })
      return false
    }
    if (!line.budget_key) {
      errorMessage.value = l(`Line #${lineNum}: Please select a Payment Component.`, `Baris #${lineNum}: Silakan pilih Komponen Pembayaran.`)
      window.scrollTo({ top: 0, behavior: 'smooth' })
      return false
    }
    if (Number(line.amount || 0) <= 0) {
      errorMessage.value = l(`Line #${lineNum}: Amount must be greater than Rp 0.`, `Baris #${lineNum}: Nominal Amount harus lebih dari Rp 0.`)
      window.scrollTo({ top: 0, behavior: 'smooth' })
      return false
    }
    if (line.payee_type === 'PARTICIPANT' && line.split_mode && line.selected_participants.length === 0) {
      errorMessage.value = l(`Line #${lineNum}: Select at least one participant to split.`, `Baris #${lineNum}: Pilih minimal 1 peserta pada tabel Split Participants.`)
      window.scrollTo({ top: 0, behavior: 'smooth' })
      return false
    }
    if (!line.notes?.trim()) {
      errorMessage.value = l(`Line #${lineNum}: Remarks/Notes is required.`, `Baris #${lineNum}: Keterangan (Remarks) wajib diisi.`)
      window.scrollTo({ top: 0, behavior: 'smooth' })
      return false
    }
    if (!line.file && !line.existing_file_path) {
      errorMessage.value = l(`Line #${lineNum}: Proof document upload is required.`, `Baris #${lineNum}: Dokumen bukti pembayaran wajib diunggah.`)
      window.scrollTo({ top: 0, behavior: 'smooth' })
      return false
    }
  }
  return true
}

async function submitPaymentForm(isSubmit = false) {
  if (!validatePaymentFormBeforeSave()) return

  showSubmitConfirmModal.value = false
  submitting.value = true
  try {
    const formData = new FormData()

    // Use EMPLOYEE scope when all lines pay enrolled Participants so Realization updates EMPLOYEE bucket accurately
    const allParticipantsEnrolled = paymentFormLines.value.every((line) => {
      if (line.payee_type !== 'PARTICIPANT') return false
      if (line.split_mode) {
        return line.selected_participants.length > 0 && line.selected_participants.every(sp => Boolean(sp.class_enrollment_id))
      }
      const matched = classScopedEnrollments.value.find(e => e.nik === line.participant_nik)
      return Boolean(matched?.class_enrollment_id)
    })

    const resolvedScope = allParticipantsEnrolled ? 'EMPLOYEE' : 'BULKY'
    formData.append('claim_scope', resolvedScope)
    formData.append('training_program_id', String(selectedProgramId.value))
    if (selectedFormClassId.value) {
      formData.append('training_class_id', String(selectedFormClassId.value))
    }
    formData.append('is_submit', isSubmit ? '1' : '0')
    if (description.value?.trim()) {
      formData.append('description', description.value.trim())
    }

    let uploadCounter = 0
    const linesPayload = []

    paymentFormLines.value.forEach((line) => {
      let fileIdx = null
      if (line.file) {
        fileIdx = uploadCounter++
        formData.append(`termin_files[${fileIdx}]`, line.file)
      }

      if (resolvedScope === 'EMPLOYEE') {
        const recipients = line.split_mode
          ? line.selected_participants
          : (() => {
              const matchedEnr = classScopedEnrollments.value.find(e => e.nik === line.participant_nik)
              return [{
                class_enrollment_id: matchedEnr?.class_enrollment_id,
                nik: line.participant_nik,
                participant_name: matchedEnr?.participant_name || line.account_name || '',
                nik_or_acc_no: line.account_number || line.participant_nik,
                acc_name: line.account_name || matchedEnr?.participant_name || '',
                bank_name: line.bank_name || '',
                amount: Number(line.amount || 0),
                dpp_amount: Number(line.include_tax ? line.dpp_amount : line.amount || 0),
                ppn_amount: Number(line.include_tax ? line.ppn_amount : 0),
                pph_amount: Number(line.include_tax ? line.pph_amount : 0),
                total_transfer: Number(line.include_tax ? line.total_transfer : line.amount || 0)
              }]
            })()

        recipients.forEach((sp) => {
          const spAmt = Number(sp.amount || 0)
          if (spAmt <= 0) return
          linesPayload.push({
            budget_key: line.budget_key,
            class_enrollment_id: sp.class_enrollment_id,
            training_class_id: selectedFormClassId.value ? Number(selectedFormClassId.value) : null,
            payee_type: 'PARTICIPANT',
            term_label: line.term_label || 'Pembayaran',
            notes: line.notes.trim(),
            amount: spAmt,
            dpp_amount: Number(sp.dpp_amount ?? spAmt),
            ppn_amount: Number(sp.ppn_amount ?? 0),
            pph_amount: Number(sp.pph_amount ?? 0),
            total_transfer: Number(sp.total_transfer ?? spAmt),
            nik_or_acc_no: sp.nik_or_acc_no || sp.nik || '',
            acc_name: sp.acc_name || sp.participant_name || '',
            bank_name: sp.bank_name || '',
            invoice_number: line.invoice_number || '',
            file_index: fileIdx,
            existing_file_path: line.existing_file_path || null,
            existing_file_name: line.existing_file_name || null
          })
        })
        return
      }

      let splitRows = null
      if (line.payee_type === 'PARTICIPANT') {
        if (line.split_mode && line.selected_participants.length > 0) {
          splitRows = line.selected_participants.map(sp => ({
            class_enrollment_id: sp.class_enrollment_id || null,
            nik: sp.nik || '',
            participant_name: sp.participant_name || '',
            nik_or_acc_no: sp.nik_or_acc_no || sp.nik || '',
            acc_name: sp.acc_name || sp.participant_name || '',
            bank_name: sp.bank_name || '',
            amount: Number(sp.amount || 0),
            dpp_amount: Number(sp.amount || 0),
            ppn_amount: 0,
            pph_amount: 0,
            total_transfer: Number(sp.amount || 0)
          }))
        } else if (line.participant_nik) {
          const matchedEnr = classScopedEnrollments.value.find(e => e.nik === line.participant_nik)
          splitRows = [{
            class_enrollment_id: matchedEnr?.class_enrollment_id || null,
            nik: line.participant_nik,
            participant_name: matchedEnr?.participant_name || line.account_name || '',
            nik_or_acc_no: line.account_number || line.participant_nik,
            acc_name: line.account_name || matchedEnr?.participant_name || '',
            bank_name: line.bank_name || '',
            amount: Number(line.amount || 0),
            dpp_amount: Number(line.include_tax ? line.dpp_amount : line.amount || 0),
            ppn_amount: Number(line.include_tax ? line.ppn_amount : 0),
            pph_amount: Number(line.include_tax ? line.pph_amount : 0),
            total_transfer: Number(line.include_tax ? line.total_transfer : line.amount || 0)
          }]
        }
      }

      linesPayload.push({
        budget_key: line.budget_key,
        training_class_id: selectedFormClassId.value ? Number(selectedFormClassId.value) : null,
        payee_type: line.payee_type,
        term_label: line.term_label || 'Pembayaran',
        notes: line.notes.trim(),
        amount: Number(line.amount || 0),
        dpp_amount: Number(line.include_tax ? line.dpp_amount : line.amount || 0),
        ppn_amount: Number(line.include_tax ? line.ppn_amount : 0),
        pph_amount: Number(line.include_tax ? line.pph_amount : 0),
        total_transfer: Number(line.include_tax ? line.total_transfer : line.amount || 0),
        nik_or_acc_no: line.account_number || '',
        acc_name: line.account_name || '',
        bank_name: line.bank_name || '',
        invoice_number: line.invoice_number || '',
        split_participants: splitRows,
        file_index: fileIdx,
        existing_file_path: line.existing_file_path || null,
        existing_file_name: line.existing_file_name || null
      })
    })

    formData.append('claim_lines', JSON.stringify(linesPayload))

    let res
    if (isEditMode.value && props.editTransactionId) {
      formData.append('_method', 'PUT')
      res = await apiClient.post(`/transactions/${props.editTransactionId}`, formData, {
        headers: { 'Content-Type': 'multipart/form-data' }
      })
    } else {
      res = await apiClient.post('/transactions', formData, {
        headers: { 'Content-Type': 'multipart/form-data' }
      })
    }

    const { data } = res
    if (isSubmit) {
      emit('created', {
        message: data.message || l('Payment submitted to Payment Details (L&D Validation).', 'Pembayaran berhasil dikirim ke daftar Detail Pembayaran (Validasi L&D).'),
        transaction: data.transaction || null
      })
    } else if (!isEditMode.value && data.transaction?.id) {
      emit('saved-draft', {
        message: data.message || l('Draft transaction saved.', 'Draft transaksi berhasil disimpan.'),
        transaction: data.transaction
      })
    } else {
      successMessage.value = data.message || l('Draft changes saved.', 'Perubahan draft berhasil disimpan.')
      if (data.transaction) {
        await hydrateEditTransaction(data.transaction)
      }
      window.scrollTo({ top: 0, behavior: 'smooth' })
    }
  } catch (err) {
    errorMessage.value = err.response?.data?.message || l('Failed to save payment.', 'Gagal menyimpan pembayaran.')
    window.scrollTo({ top: 0, behavior: 'smooth' })
  } finally {
    submitting.value = false
  }
}

function submitActiveForm(isSubmit = false) {
  if (formMode.value === 'PAYMENT_FORM') {
    submitPaymentForm(isSubmit)
  } else {
    submitForm(isSubmit)
  }
}

async function submitForm(isSubmit = false) {
  if (!validateFormBeforeSave()) return

  showSubmitConfirmModal.value = false
  submitting.value = true
  try {
    const formData = new FormData()
    formData.append('claim_scope', claimScope.value)
    formData.append('training_program_id', String(selectedProgramId.value))
    formData.append('is_submit', isSubmit ? '1' : '0')
    if (claimScope.value === 'EMPLOYEE') {
      const uniqueClassIds = [...new Set(activeTerminEntries.value.map(e => e.enroll?._classId).filter(Boolean))]
      const uniqueEnrollIds = [...new Set(activeTerminEntries.value.map(e => e.enroll?.class_enrollment_id).filter(Boolean))]
      if (uniqueClassIds.length === 1) {
        formData.append('training_class_id', String(uniqueClassIds[0]))
      }
      if (uniqueEnrollIds.length === 1) {
        formData.append('class_enrollment_id', String(uniqueEnrollIds[0]))
      }
    }
    if (description.value?.trim()) {
      formData.append('description', description.value.trim())
    }

    let uploadCounter = 0
    const linesPayload = activeTerminEntries.value.map(({ row, enroll, termin }, lineOrder) => {
      let fileIdx = null
      if (termin.file) {
        fileIdx = uploadCounter++
        formData.append(`termin_files[${fileIdx}]`, termin.file)
      }
      const lineObj = {
        budget_key: row.key,
        term_label: termin.term_label || `Termin ${lineOrder + 1}`,
        notes: termin.notes.trim(),
        amount: Number(termin.amount),
        file_index: fileIdx,
        existing_file_path: termin.existing_file_path || null,
        existing_file_name: termin.existing_file_name || null
      }
      if (claimScope.value === 'EMPLOYEE' && enroll) {
        lineObj.class_enrollment_id = enroll.class_enrollment_id
        lineObj.training_class_id = enroll._classId
      }
      return lineObj
    })

    formData.append('claim_lines', JSON.stringify(linesPayload))

    let res
    if (isEditMode.value && props.editTransactionId) {
      formData.append('_method', 'PUT')
      res = await apiClient.post(`/transactions/${props.editTransactionId}`, formData, {
        headers: { 'Content-Type': 'multipart/form-data' }
      })
    } else {
      res = await apiClient.post('/transactions', formData, {
        headers: { 'Content-Type': 'multipart/form-data' }
      })
    }

    const { data } = res
    if (isSubmit) {
      emit('created', {
        message: data.message || l('Payment / claim submitted to Multi-Approval workflow.', 'Pembayaran / klaim berhasil diajukan ke alur Multi-Approval.'),
        transaction: data.transaction || null
      })
    } else if (!isEditMode.value && data.transaction?.id) {
      emit('saved-draft', {
        message: data.message || l('Draft transaction saved.', 'Draft transaksi berhasil disimpan.'),
        transaction: data.transaction
      })
    } else {
      successMessage.value = data.message || l('Draft changes saved.', 'Perubahan draft berhasil disimpan.')
      if (data.transaction) {
        await hydrateEditTransaction(data.transaction)
      }
      window.scrollTo({ top: 0, behavior: 'smooth' })
    }
  } catch (err) {
    errorMessage.value = err.response?.data?.message || l('Failed to save payment / claim.', 'Gagal menyimpan pembayaran / klaim.')
    window.scrollTo({ top: 0, behavior: 'smooth' })
  } finally {
    submitting.value = false
  }
}
</script>

<template>
  <div class="space-y-6">
    <SubpageHeader
      :back-label="$l('Back to Transactions List', 'Kembali ke Daftar Transaksi')"
      :title="isEditMode
        ? $l(`Edit Payment / Claim: ${loadedTransaction?.trx_number || ''}`, `Edit Pembayaran / Klaim: ${loadedTransaction?.trx_number || ''}`)
        : $l('New Payment (Company/Vendor) & Claim / Reimburse', 'Buat Pembayaran (Perusahaan/Vendor) & Klaim / Reimburse')"
      :badge="$l('Maker Disposition & Payment Form', 'Disposisi Pembayaran & Klaim Maker')"
      :status-badge="loadedTransaction?.approval_status_badge || loadedTransaction?.status || ''"
      :subtitle="$l('Save as draft first or click Send Disposition to Approval so items enter Payment Details for validation & realization.', 'Simpan sebagai draf atau klik Kirim Disposisi ke Persetujuan agar rincian masuk ke Detail Pembayaran untuk proses persetujuan.')"
      @back="emit('back')"
    />

    <div v-if="successMessage" class="p-4 rounded-2xl bg-emerald-50 border border-emerald-200 text-emerald-800 flex items-center gap-2.5 text-xs font-semibold shadow-2xs">
      <CheckCircle2 class="w-4 h-4 shrink-0 text-emerald-600" />
      <span>{{ successMessage }}</span>
    </div>

    <div v-if="errorMessage" class="p-4 rounded-2xl bg-rose-50 border border-rose-200 text-rose-800 flex items-center gap-2.5 text-xs font-semibold shadow-2xs">
      <AlertCircle class="w-4 h-4 shrink-0 text-rose-600" />
      <span>{{ errorMessage }}</span>
    </div>

    <form @submit.prevent="submitActiveForm(false)" class="space-y-6">
      <!-- SECTION 1: PROGRAM, CLASS & BUDGET SUMMARY -->
      <div class="bg-white rounded-3xl p-6 border border-gray-100 shadow-2xs space-y-5">
        <div class="flex flex-wrap items-center justify-between gap-3 pb-3 border-b border-gray-100">
          <div class="flex items-center gap-2">
            <span
              class="px-3 py-1 rounded-full text-[11px] font-bold inline-flex items-center gap-1.5"
              :class="picScoped ? 'bg-amber-50 text-amber-800 border border-amber-200' : 'bg-blue-50 text-[#0067AC] border border-blue-200'"
            >
              <ShieldCheck class="w-3.5 h-3.5" />
              <span>{{ picScoped ? $l('PIC Access (Assigned Classes Only)', 'Akses PIC (Hanya Class yang Ditugaskan)') : $l('Admin / Full Access (All Programs & Classes)', 'Akses Admin (Semua Program & Class)') }}</span>
            </span>
          </div>
          <span class="text-[11px] font-bold text-[#0067AC]">
            {{ $l('Payment Form (Vendor / Split Participants)', 'Form Pembayaran (Vendor / Split Peserta)') }}
          </span>
        </div>

        <div class="grid grid-cols-1 gap-4 items-end">
          <div>
            <label class="block text-xs font-bold text-gray-700 mb-1.5">{{ $l('Select Training Program', 'Pilih Program Pelatihan') }} *</label>
            <AppSearchableSelect
              v-model="selectedProgramId"
              :options="programOptions"
              :placeholder="$l('-- Select Training Program --', '-- Pilih Program Pelatihan --')"
              :search-placeholder="$l('Search program code or title...', 'Cari kode atau judul program...')"
              input-class="bg-[#f4f6f5] rounded-xl px-3.5 py-2.5 border-transparent font-semibold text-gray-900"
            />
          </div>
        </div>

        <!-- Program Budget Ceiling Summary -->
        <div v-if="claimable" class="grid grid-cols-1 sm:grid-cols-3 gap-3">
          <div class="p-3.5 rounded-2xl bg-[#F8FAFC] border border-gray-200">
            <p class="text-[10px] font-bold uppercase text-gray-500">{{ $l('Company / Vendor (BULKY)', 'Perusahaan / Vendor (BULKY)') }}</p>
            <p
              class="text-base font-extrabold font-mono mt-0.5"
              :class="Number(claimable.totals?.bulky_remaining || 0) < 0 ? 'text-rose-600' : 'text-gray-900'"
            >
              {{ formatVarianceRupiah(claimable.totals?.bulky_remaining) }}
            </p>
            <p class="text-[10px] text-gray-500 mt-0.5">
              {{ $l('Ceiling:', 'Pagu:') }} {{ formatRupiah(claimable.totals?.bulky_budget) }} &bull;
              {{ $l('Claimed:', 'Diklaim:') }} {{ formatRupiah(claimable.totals?.bulky_claimed) }}
            </p>
          </div>
          <div class="p-3.5 rounded-2xl bg-[#F8FAFC] border border-gray-200">
            <p class="text-[10px] font-bold uppercase text-gray-500">{{ $l('Employee / Reimburse (EMPLOYEE)', 'Karyawan / Reimburse (EMPLOYEE)') }}</p>
            <p
              class="text-base font-extrabold font-mono mt-0.5"
              :class="Number(claimable.totals?.employee_remaining || 0) < 0 ? 'text-rose-600' : 'text-[#0067AC]'"
            >
              {{ formatVarianceRupiah(claimable.totals?.employee_remaining) }}
            </p>
            <p class="text-[10px] text-gray-500 mt-0.5">
              {{ $l('Ceiling:', 'Pagu:') }} {{ formatRupiah(claimable.totals?.employee_budget) }} &bull;
              {{ $l('Claimed:', 'Diklaim:') }} {{ formatRupiah(claimable.totals?.employee_claimed) }}
            </p>
          </div>
          <div class="p-3.5 rounded-2xl bg-[#EBF4FC] border border-blue-200">
            <p class="text-[10px] font-bold uppercase text-[#002855]">{{ $l('Total Program Balance / Variance', 'Total Sisa / Selisih Pagu RAB') }}</p>
            <p
              class="text-base font-extrabold font-mono mt-0.5"
              :class="Number(claimable.totals?.grand_remaining || 0) < 0 ? 'text-rose-600' : 'text-[#002855]'"
            >
              {{ formatVarianceRupiah(claimable.totals?.grand_remaining) }}
            </p>
            <p class="text-[10px] text-[#0067AC] mt-0.5">
              {{ $l('Total Cap:', 'Total Pagu:') }} {{ formatRupiah(claimable.totals?.grand_budget) }} &bull;
              {{ $l('Realized:', 'Terpakai:') }} {{ formatRupiah(claimable.totals?.grand_claimed) }}
            </p>
          </div>
        </div>

        <!-- DRAFT REMINDER BANNER (when selected program still has unsubmitted DRAFT / REVISED) -->
        <div
          v-if="!isEditMode && Array.isArray(claimable?.draft_transactions) && claimable.draft_transactions.length > 0"
          class="p-4 rounded-2xl bg-amber-50/80 border border-amber-200 text-xs space-y-2.5"
        >
          <div class="flex flex-wrap items-center justify-between gap-2">
            <div class="flex items-center gap-2 text-amber-900 font-extrabold">
              <Clock class="w-4 h-4 text-amber-600 shrink-0" />
              <span>
                {{ $l(
                  `This program has ${claimable.draft_transactions.length} saved Draft / Revised transaction(s) not yet approved:`,
                  `Program ini masih memiliki ${claimable.draft_transactions.length} dokumen Draft / Revisi yang belum diajukan:`
                ) }}
              </span>
            </div>
            <span class="text-[11px] text-amber-700 font-medium">
              {{ $l('Continue editing an existing draft, or ignore this banner to create a new document.', 'Lanjutkan edit draft yang ada, atau abaikan jika ingin membuat pengajuan baru.') }}
            </span>
          </div>

          <div class="space-y-1.5">
            <div
              v-for="d in claimable.draft_transactions"
              :key="d.id"
              class="flex flex-wrap items-center justify-between gap-2 px-3 py-2 rounded-xl bg-white border border-amber-200/80 shadow-2xs"
            >
              <div class="flex flex-wrap items-center gap-2 min-w-0">
                <span class="font-mono font-extrabold text-[#0067AC]">{{ d.trx_number }}</span>
                <span
                  class="px-2 py-0.5 rounded-full text-[10px] font-bold"
                  :class="d.claim_scope === 'BULKY' ? 'bg-indigo-50 text-indigo-700' : 'bg-blue-50 text-[#0067AC]'"
                >
                  {{ d.claim_scope === 'BULKY' ? 'BULKY (Vendor)' : 'EMPLOYEE' }}
                </span>
                <span
                  class="px-2 py-0.5 rounded-full text-[10px] font-bold"
                  :class="d.status === 'REVISED' ? 'bg-orange-50 text-orange-700' : 'bg-gray-100 text-gray-700'"
                >
                  {{ d.status }}
                </span>
                <span class="font-mono font-bold text-gray-900">{{ formatRupiah(d.amount) }}</span>
                <span class="text-gray-400 text-[11px]">({{ d.termin_count }} Termin)</span>
                <span v-if="d.description" class="text-gray-500 text-[11px] truncate max-w-[260px]" :title="d.description">
                  — {{ d.description }}
                </span>
              </div>

              <button
                type="button"
                @click="emit('open-edit', d.id)"
                class="px-3 py-1.5 rounded-xl bg-amber-500 hover:bg-amber-600 text-slate-950 font-bold text-[11px] inline-flex items-center gap-1.5 transition cursor-pointer shrink-0"
              >
                <Edit3 class="w-3.5 h-3.5" />
                <span>{{ $l(`Continue Draft (${d.trx_number})`, `Lanjutkan Edit Draft (${d.trx_number})`) }}</span>
              </button>
            </div>
          </div>
        </div>
      </div>

      <!-- EXCEL PAYMENT FORM WORKSPACE (VENDOR / PARTICIPANTS + SPLIT + OVERALL BUDGET) -->
      <div class="grid grid-cols-1 xl:grid-cols-12 gap-6 items-start">
        <!-- LEFT COLUMN (7 cols): PAYMENT FORM INPUTS -->
        <div class="xl:col-span-7 space-y-5">
          <div
            v-for="(line, lIdx) in paymentFormLines"
            :key="line.id"
            @focusin="activeFormLineIndex = lIdx"
            @click="activeFormLineIndex = lIdx"
            class="bg-white rounded-3xl border shadow-2xs overflow-hidden transition"
            :class="paymentFormLines.length > 1 && activeFormLineIndex === lIdx ? 'border-[#0067AC]/60 ring-2 ring-[#0067AC]/15' : 'border-gray-200'"
          >
            <div class="px-5 py-3.5 bg-[#002855] text-white flex flex-wrap items-center justify-between gap-2">
              <div class="flex items-center gap-2 text-xs font-extrabold">
                <Receipt class="w-4 h-4 text-sky-300" />
                <span>{{ $l(`Payment Entry #${lIdx + 1}`, `Form Pembayaran #${lIdx + 1}`) }}</span>
              </div>
              <div class="flex items-center gap-2">
                <span
                  v-if="getLineInlineBudgetSummary(line)"
                  class="px-2.5 py-0.5 rounded-full text-[10px] font-bold whitespace-nowrap"
                  :class="Number(getLineInlineBudgetSummary(line).sisa_budget) < 0 ? 'bg-rose-500/20 text-rose-100 border border-rose-300/40' : 'bg-white/15 text-sky-100 border border-white/20'"
                >
                  {{ $l('Quota:', 'Pagu:') }} {{ formatRupiah(getLineInlineBudgetSummary(line).budget) }} • {{ $l('Bal:', 'Sisa:') }} {{ formatVarianceRupiah(getLineInlineBudgetSummary(line).sisa_budget) }}
                </span>
                <button
                  v-if="paymentFormLines.length > 1"
                  type="button"
                  @click.stop="removePaymentFormLine(lIdx)"
                  class="p-1 rounded-lg hover:bg-white/15 text-white/80 hover:text-white cursor-pointer"
                >
                  <Trash2 class="w-4 h-4" />
                </button>
              </div>
            </div>

            <div class="p-5 space-y-4 text-xs">
              <!-- Live Duplicate Warning Banner -->
              <div
                v-if="isLineDuplicate(line)"
                class="p-3 rounded-2xl bg-rose-50 border border-rose-200 text-rose-800 flex items-start gap-2.5 text-[11px] font-bold"
              >
                <AlertTriangle class="w-4 h-4 text-rose-600 shrink-0 mt-0.5" />
                <span>
                  {{ $l(
                    'Please check first: there was already a previous payment with matching Program, Payment Purpose, and Account Number/NIK!',
                    'Mohon cek terlebih dahulu: sudah ada pembayaran sebelumnya untuk Program, Komponen Pembayaran, dan No. Rekening / NIK yang sama!'
                  ) }}
                </span>
              </div>

              <!-- Payee Type Toggle: Vendor vs Participants -->
              <div>
                <label class="block font-bold text-gray-700 mb-1.5">{{ $l('Payee Type (Who receives payment?)', 'Tujuan Pembayaran (Vendor / Peserta)') }}</label>
                <div class="grid grid-cols-2 gap-2 p-1 bg-gray-100 rounded-xl" :class="{ 'opacity-60': !selectedProgramId }">
                  <button
                    type="button"
                    :disabled="!selectedProgramId"
                    @click="onPayeeTypePicked(line, 'VENDOR')"
                    class="py-2 px-3 rounded-lg font-bold transition flex items-center justify-center gap-1.5"
                    :class="[
                      !selectedProgramId ? 'cursor-not-allowed' : 'cursor-pointer',
                      line.payee_type === 'VENDOR' ? 'bg-[#0067AC] text-white shadow-2xs' : 'text-gray-600 hover:text-gray-900'
                    ]"
                  >
                    <Building2 class="w-3.5 h-3.5" />
                    <span>{{ $l('Vendor / External', 'Vendor / Eksternal') }}</span>
                  </button>
                  <button
                    type="button"
                    :disabled="!selectedProgramId"
                    @click="onPayeeTypePicked(line, 'PARTICIPANT')"
                    class="py-2 px-3 rounded-lg font-bold transition flex items-center justify-center gap-1.5"
                    :class="[
                      !selectedProgramId ? 'cursor-not-allowed' : 'cursor-pointer',
                      line.payee_type === 'PARTICIPANT' ? 'bg-[#0067AC] text-white shadow-2xs' : 'text-gray-600 hover:text-gray-900'
                    ]"
                  >
                    <Users class="w-3.5 h-3.5" />
                    <span>{{ $l('Participants / Employees', 'Peserta / Karyawan') }}</span>
                  </button>
                </div>
              </div>

              <!-- Vendor Selector vs Participant Selector + Split Toggle -->
              <div v-if="line.payee_type === 'VENDOR'" class="grid grid-cols-1 md:grid-cols-2 gap-3">
                <div>
                  <div class="flex items-center justify-between gap-2 mb-1">
                    <label class="block font-bold text-gray-700">{{ $l('Vendor (Configured on Program Budget)', 'Vendor (Sesuai Budget Program)') }}</label>
                    <label v-if="hasOnlyTbdOrNoVendor" class="inline-flex items-center gap-1 text-[10px] font-bold text-[#0067AC] cursor-pointer">
                      <input type="checkbox" v-model="showAllMasterVendors" class="rounded text-[#0067AC]" />
                      <span>{{ $l('All Master', 'Semua Master') }}</span>
                    </label>
                  </div>
                  <AppSearchableSelect
                    :model-value="line.vendor_id"
                    @update:model-value="onVendorPicked(line, $event)"
                    :options="vendorSelectOptions"
                    :placeholder="programVendors.length > 0 ? $l('-- Select Program Budget Vendor --', '-- Pilih Vendor Budget Program --') : $l('No vendor set in Program Budget', 'Belum ada vendor di Budget Program')"
                    :search-placeholder="$l('Search vendor name or bank...', 'Cari nama vendor atau bank...')"
                    input-class="bg-[#f4f6f5] rounded-xl px-3 py-2 border-transparent font-semibold"
                  />
                </div>
                <div>
                  <label class="block font-bold text-gray-700 mb-1">{{ $l('Payment Component (Auto-fill Amount)', 'Komponen Pembayaran (Auto-fill Nominal)') }} *</label>
                  <AppSearchableSelect
                    :model-value="line.budget_key"
                    @update:model-value="onComponentPicked(line, $event)"
                    :options="componentSelectOptions"
                    :placeholder="$l('-- Select Component --', '-- Pilih Komponen --')"
                    input-class="bg-[#f4f6f5] rounded-xl px-3 py-2 border-transparent font-semibold"
                  />
                </div>
              </div>

              <div v-else-if="line.payee_type === 'PARTICIPANT'" class="space-y-3">
                <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                  <div>
                    <label class="block font-bold text-gray-700 mb-1">{{ $l('Payment Component (Auto-fill Amount)', 'Komponen Pembayaran (Auto-fill Nominal)') }} *</label>
                    <AppSearchableSelect
                      :model-value="line.budget_key"
                      @update:model-value="onComponentPicked(line, $event)"
                      :options="componentSelectOptions"
                      :placeholder="$l('-- Select Component --', '-- Pilih Komponen --')"
                      input-class="bg-[#f4f6f5] rounded-xl px-3 py-2 border-transparent font-semibold"
                    />
                  </div>
                  <div>
                    <label class="block font-bold text-gray-700 mb-1">{{ $l('Split Type', 'Metode Pembayaran Peserta') }}</label>
                    <div class="grid grid-cols-2 gap-1 p-1 bg-gray-100 rounded-xl">
                      <button
                        type="button"
                        @click="line.split_mode = false"
                        class="py-1.5 px-2 rounded-lg font-bold text-[11px] cursor-pointer"
                        :class="!line.split_mode ? 'bg-white text-[#0067AC] shadow-2xs' : 'text-gray-600'"
                      >
                        {{ $l('Single NIK', '1 Karyawan') }}
                      </button>
                      <button
                        type="button"
                        @click="line.split_mode = true"
                        class="py-1.5 px-2 rounded-lg font-bold text-[11px] cursor-pointer"
                        :class="line.split_mode ? 'bg-white text-[#0067AC] shadow-2xs' : 'text-gray-600'"
                      >
                        {{ $l('Split Participants', 'Split Beberapa Peserta') }}
                      </button>
                    </div>
                  </div>
                </div>

                <div v-if="!line.split_mode">
                  <label class="block font-bold text-gray-700 mb-1">{{ $l('Participant NIK / Employee (Auto-fill Bank)', 'NIK / Karyawan Penerima (Auto-fill Rekening)') }}</label>
                  <AppSearchableSelect
                    :model-value="line.participant_nik"
                    @update:model-value="onSingleParticipantPicked(line, $event)"
                    :options="participantSelectOptions"
                    :placeholder="$l('-- Select Participant NIK --', '-- Pilih NIK / Nama Karyawan --')"
                    :search-placeholder="$l('Search NIK or name...', 'Cari NIK atau nama...')"
                    input-class="bg-[#f4f6f5] rounded-xl px-3 py-2 border-transparent font-semibold"
                  />
                </div>
              </div>

              <div v-else class="grid grid-cols-1 md:grid-cols-2 gap-3 items-center">
                <div class="p-3 rounded-xl bg-amber-50/70 border border-amber-200 text-amber-900 text-[11px] font-semibold">
                  {{
                    !selectedProgramId
                      ? $l('Select a Training Program above first, then choose Payee Type.', 'Pilih Program Pelatihan di atas terlebih dahulu, lalu pilih Tujuan Pembayaran.')
                      : $l('Choose Payee Type above (Vendor / External or Participants / Employees) to pick recipient.', 'Pilih Tujuan Pembayaran di atas (Vendor / Eksternal atau Peserta / Karyawan).')
                  }}
                </div>
                <div>
                  <label class="block font-bold text-gray-700 mb-1">{{ $l('Payment Component (Auto-fill Amount)', 'Komponen Pembayaran (Auto-fill Nominal)') }} *</label>
                  <AppSearchableSelect
                    :model-value="line.budget_key"
                    @update:model-value="onComponentPicked(line, $event)"
                    :options="componentSelectOptions"
                    :disabled="!selectedProgramId || !line.payee_type"
                    :placeholder="$l('-- Select Component --', '-- Pilih Komponen --')"
                    input-class="bg-[#f4f6f5] rounded-xl px-3 py-2 border-transparent font-semibold"
                  />
                </div>
              </div>

              <!-- Amount + Optional Tax Checklist (DPP, PPN, PPh, Transfer Amount) -->
              <div class="p-3.5 rounded-2xl bg-[#F8FAFC] border border-gray-200 space-y-3" :class="{ 'opacity-60': !selectedProgramId || !line.payee_type }">
                <div class="flex flex-wrap items-center justify-between gap-2 pb-1 border-b border-gray-200/70">
                  <label class="inline-flex items-center gap-2 font-bold text-gray-800 select-none" :class="(!selectedProgramId || !line.payee_type) ? 'cursor-not-allowed' : 'cursor-pointer'">
                    <input
                      type="checkbox"
                      :disabled="!selectedProgramId || !line.payee_type"
                      :checked="line.include_tax"
                      @change="onToggleIncludeTax(line, $event.target.checked)"
                      class="w-4 h-4 rounded text-[#0067AC] border-gray-300 disabled:cursor-not-allowed"
                    />
                    <span>{{ $l('Include Tax Calculation? (DPP, PPN, PPh)', 'Include Pajak? (DPP, PPN, PPh)') }}</span>
                  </label>
                  <span class="text-[10px] text-gray-500 font-medium">
                    {{ $l('Amount auto-fills from remaining component budget and remains editable.', 'Nominal otomatis terisi dari sisa budget komponen dan dapat diedit.') }}
                  </span>
                </div>

                <div class="grid gap-2.5" :class="line.include_tax ? 'grid-cols-2 md:grid-cols-5' : 'grid-cols-1 sm:grid-cols-2'">
                  <div>
                    <label class="block text-[10px] font-bold uppercase text-gray-600 mb-1">{{ $l('Amount (Rp)', 'Nominal Amount') }} *</label>
                    <AppNumberInput
                      :model-value="line.amount"
                      :disabled="!selectedProgramId || !line.payee_type"
                      @update:model-value="onFormAmountInput(line, $event)"
                      input-class="font-extrabold text-gray-900"
                      placeholder="0"
                    />
                  </div>
                  <template v-if="line.include_tax">
                    <div>
                      <label class="block text-[10px] font-bold uppercase text-gray-600 mb-1">{{ $l('DPP (Base)', 'DPP (Harga Dasar)') }}</label>
                      <AppNumberInput
                        :model-value="line.dpp_amount"
                        :disabled="!selectedProgramId || !line.payee_type"
                        @update:model-value="onFormDppInput(line, $event)"
                        placeholder="0"
                      />
                    </div>
                    <div>
                      <div class="flex items-center justify-between mb-1">
                        <label class="text-[10px] font-bold uppercase text-gray-600">PPN (+)</label>
                        <button type="button" :disabled="!selectedProgramId || !line.payee_type" @click="line.ppn_amount = Math.round(Number(line.dpp_amount || 0) * 0.11); recalcLineTax(line)" class="text-[9px] font-bold text-[#0067AC] hover:underline cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed">11%</button>
                      </div>
                      <AppNumberInput
                        :model-value="line.ppn_amount"
                        :disabled="!selectedProgramId || !line.payee_type"
                        @update:model-value="line.ppn_amount = Number($event || 0); recalcLineTax(line)"
                        placeholder="0"
                      />
                    </div>
                    <div>
                      <div class="flex items-center justify-between mb-1">
                        <label class="text-[10px] font-bold uppercase text-gray-600">PPh (-)</label>
                        <button type="button" :disabled="!selectedProgramId || !line.payee_type" @click="line.pph_amount = Math.round(Number(line.dpp_amount || 0) * 0.02); recalcLineTax(line)" class="text-[9px] font-bold text-[#0067AC] hover:underline cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed">2%</button>
                      </div>
                      <AppNumberInput
                        :model-value="line.pph_amount"
                        :disabled="!selectedProgramId || !line.payee_type"
                        @update:model-value="line.pph_amount = Number($event || 0); recalcLineTax(line)"
                        placeholder="0"
                      />
                    </div>
                  </template>
                  <div>
                    <label class="block text-[10px] font-bold uppercase text-[#0067AC] mb-1">{{ $l('Transfer Amount', 'Total Transfer') }}</label>
                    <div class="w-full bg-[#EBF4FC] rounded-xl px-3 py-2 border border-blue-200 font-mono font-extrabold text-[#002855] text-right">
                      {{ formatRupiah(line.total_transfer) }}
                    </div>
                  </div>
                </div>
              </div>

              <!-- Account Number, Account Name, Bank Name, Invoice Number (Single / Vendor) -->
              <div v-if="!(line.payee_type === 'PARTICIPANT' && line.split_mode)" class="grid grid-cols-1 md:grid-cols-4 gap-2.5" :class="{ 'opacity-60': !selectedProgramId || !line.payee_type }">
                <div>
                  <label class="block font-bold text-gray-700 mb-1">{{ $l('Bank Name', 'Nama Bank') }}</label>
                  <input v-model="line.bank_name" :disabled="!selectedProgramId || !line.payee_type" type="text" placeholder="Bank Mandiri / BWS" class="w-full bg-[#f4f6f5] rounded-xl px-3 py-2 border border-gray-200 focus:bg-white focus:border-[#0067AC] focus:outline-none disabled:bg-gray-100 disabled:cursor-not-allowed" />
                </div>
                <div>
                  <label class="block font-bold text-gray-700 mb-1">{{ $l('Account Number / NIK', 'No. Rekening / NIK') }}</label>
                  <input v-model="line.account_number" :disabled="!selectedProgramId || !line.payee_type" type="text" placeholder="465435434" class="w-full bg-[#f4f6f5] rounded-xl px-3 py-2 border border-gray-200 font-mono focus:bg-white focus:border-[#0067AC] focus:outline-none disabled:bg-gray-100 disabled:cursor-not-allowed" />
                </div>
                <div>
                  <label class="block font-bold text-gray-700 mb-1">{{ $l('Account Name', 'Nama Rekening') }}</label>
                  <input v-model="line.account_name" :disabled="!selectedProgramId || !line.payee_type" type="text" placeholder="Nama Rekening" class="w-full bg-[#f4f6f5] rounded-xl px-3 py-2 border border-gray-200 focus:bg-white focus:border-[#0067AC] focus:outline-none disabled:bg-gray-100 disabled:cursor-not-allowed" />
                </div>
                <div>
                  <label class="block font-bold text-gray-700 mb-1">{{ $l('Invoice Number', 'Nomor Invoice') }}</label>
                  <input v-model="line.invoice_number" :disabled="!selectedProgramId || !line.payee_type" type="text" placeholder="INV/2026/001" class="w-full bg-[#f4f6f5] rounded-xl px-3 py-2 border border-gray-200 font-mono focus:bg-white focus:border-[#0067AC] focus:outline-none disabled:bg-gray-100 disabled:cursor-not-allowed" />
                </div>
              </div>

              <!-- Split Type: Selected Participants Table (Lampiran 8) -->
              <div v-if="line.payee_type === 'PARTICIPANT' && line.split_mode" class="border border-blue-200 rounded-2xl overflow-hidden">
                <div class="px-4 py-2.5 bg-blue-50 border-b border-blue-200 flex flex-wrap items-center justify-between gap-2">
                  <div class="flex items-center gap-2">
                    <CheckSquare class="w-4 h-4 text-[#0067AC]" />
                    <span class="font-extrabold text-[#002855]">
                      {{ $l('Selected Participants (Split Breakdown)', 'Peserta Terpilih (Breakdown per Orang)') }}
                    </span>
                    <span class="px-2 py-0.5 rounded-full bg-white text-[#0067AC] font-bold text-[10px]">
                      {{ line.selected_participants.length }} {{ $l('checked', 'dipilih') }}
                    </span>
                  </div>
                  <div class="flex items-center gap-2 flex-wrap">
                    <label class="inline-flex items-center gap-1 text-[11px] font-bold text-gray-700 cursor-pointer">
                      <input type="checkbox" v-model="line.split_equal" @change="line.split_equal && distributeEqually(line)" class="rounded text-[#0067AC]" />
                      <span>{{ $l('Split Equally', 'Bagi Rata') }}</span>
                    </label>
                    <button
                      type="button"
                      :disabled="!line.budget_key || line.selected_participants.length === 0"
                      @click="fillSplitByRemainingBudget(line)"
                      class="px-2.5 py-1 rounded-lg bg-emerald-50 hover:bg-emerald-100 text-emerald-700 border border-emerald-200 font-bold text-[10px] transition disabled:opacity-50 disabled:cursor-not-allowed cursor-pointer"
                      :title="$l('Auto-fill each participant with their remaining budget for this component', 'Isi otomatis nominal tiap peserta sesuai sisa pagu masing-masing')"
                    >
                      {{ $l('Fill by Quota', 'Isi Sesuai Pagu') }}
                    </button>
                    <button
                      type="button"
                      @click="selectAllClassParticipantsForSplit(line)"
                      class="px-2.5 py-1 rounded-lg bg-[#0067AC] hover:bg-[#00528c] text-white font-bold text-[10px] cursor-pointer"
                    >
                      {{ $l(`Select All (${classScopedEnrollments.length})`, `Pilih Semua (${classScopedEnrollments.length})`) }}
                    </button>
                  </div>
                </div>

                <!-- Participant Checklist Picker -->
                <div class="max-h-40 overflow-y-auto p-2.5 bg-gray-50 border-b border-gray-200 flex flex-wrap gap-1.5">
                  <button
                    v-for="emp in classScopedEnrollments"
                    :key="`${emp.class_enrollment_id}-${emp.nik}`"
                    type="button"
                    @click="toggleParticipantInSplit(line, emp)"
                    class="px-2.5 py-1 rounded-lg border text-[11px] font-semibold transition cursor-pointer flex items-center gap-1.5"
                    :class="isParticipantChecked(line, emp) ? 'bg-[#0067AC] text-white border-[#0067AC]' : 'bg-white text-gray-700 border-gray-300 hover:border-[#0067AC]'"
                  >
                    <span>{{ emp.participant_name }}</span>
                    <span class="opacity-75 font-mono text-[10px]">({{ emp.nik }})</span>
                    <span
                      class="px-1.5 py-0.5 rounded text-[9px] font-bold"
                      :class="isParticipantChecked(line, emp)
                        ? (isParticipantPresent(emp) ? 'bg-white/20 text-white' : 'bg-rose-500 text-white')
                        : isParticipantPresent(emp)
                          ? 'bg-emerald-50 text-emerald-700 border border-emerald-200'
                          : 'bg-rose-100 text-rose-700 border border-rose-300'"
                    >
                      {{ formatAttendanceTag(emp) }}
                    </span>
                  </button>
                  <p v-if="classScopedEnrollments.length === 0" class="text-[11px] text-gray-400 italic p-1">
                    {{ $l('No enrolled participants found in selected program.', 'Belum ada peserta terdaftar pada program ini.') }}
                  </p>
                </div>

                <!-- Selected Participants Editable Amounts Table -->
                <table class="w-full text-[11px]">
                  <thead class="bg-gray-100 text-gray-700 font-bold">
                    <tr>
                      <th class="px-3 py-2 text-left">{{ $l('Name', 'Nama Peserta') }}</th>
                      <th class="px-3 py-2 text-left">NIK / No. Rekening</th>
                      <th class="px-3 py-2 text-left">{{ $l('Acc Name', 'Nama Rekening') }}</th>
                      <th class="px-3 py-2 text-right whitespace-nowrap">{{ $l('Remaining Quota', 'Sisa Pagu') }}</th>
                      <th class="px-3 py-2 text-right w-40">{{ $l('Amount (Rp)', 'Nominal (Rp)') }}</th>
                    </tr>
                  </thead>
                  <tbody class="divide-y divide-gray-100 bg-white">
                    <tr v-for="sp in line.selected_participants" :key="`${sp.class_enrollment_id}-${sp.nik}`">
                      <td class="px-3 py-2 font-bold text-gray-900">{{ sp.participant_name }}</td>
                      <td class="px-3 py-2">
                        <input v-model="sp.nik_or_acc_no" type="text" class="w-full bg-gray-50 rounded px-2 py-1 border border-gray-200 font-mono text-[11px]" />
                      </td>
                      <td class="px-3 py-2">
                        <input v-model="sp.acc_name" type="text" class="w-full bg-gray-50 rounded px-2 py-1 border border-gray-200 text-[11px]" />
                      </td>
                      <td class="px-3 py-2 text-right font-mono font-bold whitespace-nowrap" :class="!line.budget_key ? 'text-gray-400' : getSplitParticipantBudgetInfo(line, sp).remaining < 0 ? 'text-rose-600' : 'text-emerald-700'">
                        {{ line.budget_key ? formatVarianceRupiah(getSplitParticipantBudgetInfo(line, sp).remaining) : '-' }}
                      </td>
                      <td class="px-3 py-2">
                        <AppNumberInput
                          :model-value="sp.amount"
                          size="sm"
                          align="right"
                          @update:model-value="sp.amount = Number($event || 0); line.split_equal = false; syncAmountFromSplitRows(line)"
                          :input-class="getSplitParticipantBudgetInfo(line, sp).over ? '!bg-rose-50/50 !border-rose-400 !text-rose-700' : ''"
                        />
                        <span v-if="getSplitParticipantBudgetInfo(line, sp).over" class="block text-[9px] font-bold text-rose-600 text-right mt-0.5">
                          {{ $l('Exceeds quota', 'Melebihi pagu') }}
                        </span>
                      </td>
                    </tr>
                    <tr v-if="line.selected_participants.length === 0">
                      <td colspan="5" class="px-3 py-4 text-center text-gray-400">{{ $l('Click participant badges above to include in split table.', 'Klik badge peserta di atas untuk memasukkan ke tabel split.') }}</td>
                    </tr>
                  </tbody>
                  <tfoot v-if="line.selected_participants.length > 0" class="bg-gray-100 font-extrabold text-gray-900">
                    <tr>
                      <td colspan="4" class="px-3 py-2 text-right">Total Split</td>
                      <td class="px-3 py-2 text-right font-mono text-[#0067AC]">{{ formatRupiah(line.amount) }}</td>
                    </tr>
                  </tfoot>
                </table>
              </div>

              <!-- Remarks & Proof Document Upload -->
              <div class="grid grid-cols-1 md:grid-cols-12 gap-3 items-end" :class="{ 'opacity-60': !selectedProgramId || !line.payee_type }">
                <div class="md:col-span-3">
                  <label class="block font-bold text-gray-700 mb-1">{{ $l('Term Label', 'Termin / Tahap') }}</label>
                  <input v-model="line.term_label" :disabled="!selectedProgramId || !line.payee_type" type="text" list="payment-term-presets" class="w-full bg-[#f4f6f5] rounded-xl px-3 py-2 border border-gray-200 focus:bg-white focus:border-[#0067AC] focus:outline-none disabled:bg-gray-100 disabled:cursor-not-allowed" />
                  <datalist id="payment-term-presets">
                    <option v-for="tp in termLabelPresets" :key="tp" :value="tp" />
                  </datalist>
                </div>
                <div class="md:col-span-5">
                  <label class="block font-bold text-gray-700 mb-1">{{ $l('Remarks / Notes *', 'Keterangan / Remarks *') }}</label>
                  <input v-model="line.notes" :disabled="!selectedProgramId || !line.payee_type" type="text" :placeholder="$l('e.g. DP 50% hotel / Uang saku batch 1...', 'Contoh: DP hotel / Reimburse uang saku...')" class="w-full bg-[#f4f6f5] rounded-xl px-3 py-2 border border-gray-200 focus:bg-white focus:border-[#0067AC] focus:outline-none disabled:bg-gray-100 disabled:cursor-not-allowed" />
                </div>
                <div class="md:col-span-4">
                  <label class="block font-bold text-gray-700 mb-1">{{ $l('Proof Document (Browse) *', 'Dokumen Bukti (Browse) *') }}</label>
                  <div class="flex items-center gap-1.5 bg-[#f4f6f5] rounded-xl px-2.5 py-1.5 border border-gray-200">
                    <Paperclip class="w-3.5 h-3.5 text-[#0067AC] shrink-0" />
                    <span class="truncate text-[11px] font-semibold flex-1" :class="line.file_name || line.existing_file_name ? 'text-gray-900' : 'text-gray-400'">
                      {{ line.file_name || line.existing_file_name || $l('Browse file...', 'Pilih bukti...') }}
                    </span>
                    <label
                      class="px-2 py-1 rounded-lg bg-blue-100 text-[#0067AC] font-bold text-[10px] shrink-0"
                      :class="(!selectedProgramId || !line.payee_type) ? 'opacity-60 cursor-not-allowed pointer-events-none' : 'hover:bg-blue-200 cursor-pointer'"
                    >
                      <span>Browse</span>
                      <input type="file" :disabled="!selectedProgramId || !line.payee_type" accept=".pdf,.jpg,.jpeg,.png" class="hidden" @change="onFormLineFileSelected($event, line)" />
                    </label>
                  </div>
                </div>
              </div>
            </div>
          </div>

          <button
            type="button"
            :disabled="!selectedProgramId"
            @click="addPaymentFormLine"
            class="w-full py-3 rounded-2xl border-2 border-dashed border-gray-300 text-xs font-extrabold text-[#0067AC] transition flex items-center justify-center gap-1.5"
            :class="!selectedProgramId ? 'opacity-50 cursor-not-allowed' : 'hover:border-[#0067AC] hover:bg-blue-50/40 cursor-pointer'"
          >
            <Plus class="w-4 h-4" />
            <span>{{ $l('[+] Add Another Payment Component Row', '[+] Tambah Baris Komponen Pembayaran Lainnya') }}</span>
          </button>
        </div>

        <!-- RIGHT COLUMN (5 cols): PIC VIEW + OVERALL BUDGET TABLE + PAYMENT HISTORY (Lampiran 7 & 9) -->
        <div class="xl:col-span-5 space-y-5 xl:sticky xl:top-4 self-start">
          <!-- Unified PIC View & Overall Program Budget Card -->
          <div class="bg-white rounded-3xl border border-gray-200 shadow-2xs overflow-hidden">
            <!-- PIC View Section -->
            <div class="p-5 space-y-3 border-b border-gray-200">
              <div class="flex items-center justify-between gap-2 border-b border-gray-100 pb-2.5">
                <div class="flex items-center gap-2 min-w-0">
                  <h4 class="text-xs font-extrabold uppercase tracking-wider text-[#002855] shrink-0">{{ $l('PIC View & Budget Control', 'PIC View & Kontrol Budget') }}</h4>
                  <span v-if="paymentFormLines.length > 1" class="px-1.5 py-0.5 rounded bg-[#002855] text-white text-[10px] font-bold shrink-0">
                    #{{ activeFormLineIndex + 1 }}
                  </span>
                  <span v-if="activeSummaryRow" class="px-2 py-0.5 rounded-full bg-blue-50 text-[#0067AC] text-[10px] font-bold border border-blue-200 truncate">
                    {{ livePicViewData.badge }}
                  </span>
                </div>
                <span v-if="selectedFormClassObj" class="font-mono text-[11px] font-bold text-[#0067AC] shrink-0">{{ selectedFormClassObj.class_code }}</span>
              </div>
              <div v-if="activeSummaryRow" class="grid grid-cols-3 gap-2 text-xs">
                <div class="p-2.5 rounded-xl bg-gray-50 border border-gray-200">
                  <span class="text-[10px] font-bold text-gray-500 block">Max Budget</span>
                  <span class="font-mono font-extrabold text-gray-900">{{ formatRupiah(activeSummaryRow.budget ?? activeSummaryRow.base_budget) }}</span>
                </div>
                <div class="p-2.5 rounded-xl bg-gray-50 border border-gray-200">
                  <span class="text-[10px] font-bold text-gray-500 block">Realisasi</span>
                  <span class="font-mono font-extrabold text-[#0067AC]">{{ formatRupiah(activeSummaryRow.realization ?? activeSummaryRow.total_claimed) }}</span>
                </div>
                <div class="p-2.5 rounded-xl border" :class="Number(activeSummaryRow.sisa_budget ?? activeSummaryRow.remaining ?? 0) < 0 ? 'bg-rose-50 border-rose-200' : 'bg-emerald-50 border-emerald-200'">
                  <span class="text-[10px] font-bold block" :class="Number(activeSummaryRow.sisa_budget ?? activeSummaryRow.remaining ?? 0) < 0 ? 'text-rose-700' : 'text-emerald-700'">Sisa Budget</span>
                  <span class="font-mono font-extrabold" :class="Number(activeSummaryRow.sisa_budget ?? activeSummaryRow.remaining ?? 0) < 0 ? 'text-rose-600' : 'text-emerald-700'">
                    {{ formatVarianceRupiah(activeSummaryRow.sisa_budget ?? activeSummaryRow.remaining) }}
                  </span>
                </div>
              </div>
              <p v-else class="text-xs text-gray-400">{{ $l('Select a program to view budget summary.', 'Pilih program untuk melihat pagu anggaran.') }}</p>
            </div>

            <!-- Overall Program/Class Budget vs Realization Table (Dynamic by Vendor vs Participant) -->
            <div class="px-5 py-3 bg-[#F8FAFC] border-b border-gray-200 flex flex-wrap items-center justify-between gap-2">
              <div>
                <h4 class="text-xs font-extrabold text-[#002855]">{{ $l('Overall Program Budget vs Realization', 'Overall Budget vs Realisasi Program') }}</h4>
                <span class="inline-block mt-0.5 px-2 py-0.5 rounded-full bg-blue-50 text-[#0067AC] text-[10px] font-bold border border-blue-200">
                  {{ liveOverallData.badge }}
                </span>
              </div>
              <span class="text-[10px] font-bold text-gray-500">{{ liveOverallData.rows.length }} {{ $l('Items', 'Item') }}</span>
            </div>
            <div class="overflow-x-auto">
              <table class="w-full text-[10.5px]">
                <thead class="bg-[#002855] text-white">
                  <tr>
                    <th class="px-2.5 py-2 text-left whitespace-nowrap">Item</th>
                    <th class="px-2.5 py-2 text-right whitespace-nowrap">Budget</th>
                    <th class="px-2.5 py-2 text-right whitespace-nowrap">Realization</th>
                    <th class="px-2.5 py-2 text-right whitespace-nowrap">Sisa Budget</th>
                    <th class="px-2.5 py-2 text-center whitespace-nowrap">Status</th>
                  </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                  <tr v-for="ov in liveOverallData.rows" :key="ov.key" class="hover:bg-blue-50/30">
                    <td class="px-2.5 py-2 font-bold text-gray-800">{{ locale === 'en' ? ov.label_en : ov.label_id }}</td>
                    <td class="px-2.5 py-2 text-right font-mono whitespace-nowrap">{{ formatRupiah(ov.budget) }}</td>
                    <td class="px-2.5 py-2 text-right font-mono text-[#0067AC] whitespace-nowrap">{{ formatRupiah(ov.realization) }}</td>
                    <td class="px-2.5 py-2 text-right font-mono font-bold whitespace-nowrap" :class="Number(ov.sisa_budget) < 0 ? 'text-rose-600' : 'text-emerald-700'">
                      {{ formatVarianceRupiah(ov.sisa_budget) }}
                    </td>
                    <td class="px-2.5 py-2 text-center whitespace-nowrap">
                      <span
                        class="inline-block px-2 py-0.5 rounded-full text-[10px] font-extrabold whitespace-nowrap"
                        :class="ov.status === 'Over Budget' ? 'bg-rose-100 text-rose-700' : 'bg-emerald-100 text-emerald-700'"
                      >
                        {{ ov.status }}
                      </span>
                    </td>
                  </tr>
                  <tr v-if="!liveOverallData.rows.length">
                    <td colspan="5" class="px-2.5 py-4 text-center text-gray-400">{{ $l('No budget items configured yet.', 'Belum ada item budget.') }}</td>
                  </tr>
                </tbody>
                <tfoot v-if="claimable" class="bg-gray-100 font-extrabold text-gray-900 border-t border-gray-300">
                  <tr>
                    <td class="px-2.5 py-2 whitespace-nowrap">Total</td>
                    <td class="px-2.5 py-2 text-right font-mono whitespace-nowrap">{{ formatRupiah(liveOverallData.totals.budget) }}</td>
                    <td class="px-2.5 py-2 text-right font-mono text-[#0067AC] whitespace-nowrap">{{ formatRupiah(liveOverallData.totals.realization) }}</td>
                    <td class="px-2.5 py-2 text-right font-mono whitespace-nowrap" :class="Number(liveOverallData.totals.sisa_budget) < 0 ? 'text-rose-600' : 'text-emerald-700'">
                      {{ formatVarianceRupiah(liveOverallData.totals.sisa_budget) }}
                    </td>
                    <td class="px-2.5 py-2 text-center whitespace-nowrap">
                      <span
                        class="inline-block px-2 py-0.5 rounded-full text-[10px] font-extrabold whitespace-nowrap"
                        :class="liveOverallData.totals.status === 'Over Budget' ? 'bg-rose-100 text-rose-700' : 'bg-emerald-100 text-emerald-700'"
                      >
                        {{ liveOverallData.totals.status }}
                      </span>
                    </td>
                  </tr>
                </tfoot>
              </table>
            </div>
          </div>

          <!-- Payment History Panel -->
          <div class="bg-white rounded-3xl p-5 border border-gray-200 shadow-2xs space-y-3">
            <div class="flex items-center justify-between border-b border-gray-100 pb-2.5">
              <div class="flex items-center gap-1.5 text-xs font-extrabold text-[#002855]">
                <History class="w-4 h-4 text-[#0067AC]" />
                <span>{{ $l('Payment History (Program / Class)', 'Riwayat Pembayaran (Program / Class)') }}</span>
              </div>
              <span class="text-[10px] font-bold text-gray-500">{{ (claimable?.payment_history || []).length }} {{ $l('records', 'data') }}</span>
            </div>
            <div class="max-h-60 overflow-y-auto space-y-2 text-[11px]">
              <div
                v-for="(h, hIdx) in (claimable?.payment_history || [])"
                :key="hIdx"
                class="p-2.5 rounded-xl bg-gray-50 border border-gray-200 flex items-center justify-between gap-2"
              >
                <div class="min-w-0">
                  <div class="flex items-center gap-1.5 font-bold text-gray-900">
                    <span class="font-mono text-[#0067AC]">{{ h.trx_number }}</span>
                    <span>&bull; {{ h.category }}</span>
                  </div>
                  <div class="text-[10px] text-gray-500 truncate">{{ h.acc_name || h.maker_name }} ({{ h.nik_or_acc_no || '-' }}) &bull; {{ h.date }}</div>
                </div>
                <div class="text-right shrink-0">
                  <div class="font-mono font-extrabold text-gray-900">{{ formatRupiah(h.amount) }}</div>
                  <span class="px-1.5 py-0.5 rounded bg-blue-50 text-[#0067AC] text-[9px] font-bold">{{ h.status }}</span>
                </div>
              </div>
              <p v-if="!(claimable?.payment_history || []).length" class="text-center text-gray-400 py-3">
                {{ $l('No payment history recorded yet.', 'Belum ada riwayat pembayaran pada program ini.') }}
              </p>
            </div>
          </div>
        </div>
      </div>

      <!-- SECTION 3: OVERALL NOTES & DISPOSISI TO PAYMENT DETAILS -->
      <div class="bg-white rounded-3xl p-6 border border-gray-100 shadow-2xs space-y-5">
        <div class="grid grid-cols-1 lg:grid-cols-2 gap-5">
          <div>
            <label class="block text-xs font-bold text-gray-700 mb-1.5">{{ $l('Overall Transaction Summary / Remarks (Optional)', 'Ringkasan / Catatan Umum Transaksi (Opsional)') }}</label>
            <textarea
              v-model="description"
              rows="3"
              :placeholder="$l('Auto-generated from termin details if left blank, or enter summary remarks...', 'Otomatis dirangkum dari termin jika dikosongkan, atau tulis catatan ringkasan...')"
              class="w-full bg-[#f4f6f5] rounded-2xl px-4 py-3 text-xs font-medium border border-gray-200 focus:bg-white focus:border-[#0067AC] focus:outline-none"
            ></textarea>
          </div>

          <!-- Disposisi Flow Preview (Maker -> Payment Details CF -> Payment Form PF) -->
          <div class="p-4 rounded-2xl bg-[#F8FAFC] border border-gray-200 space-y-2.5">
            <div class="flex items-center justify-between">
              <span class="text-xs font-extrabold text-[#002855] flex items-center gap-1.5">
                <Send class="w-4 h-4 text-[#0067AC]" />
                <span>{{ $l('Disposition Flow to Payment Approval', 'Alur Disposisi ke Persetujuan Pembayaran') }}</span>
              </span>
              <span class="text-[10px] font-bold px-2 py-0.5 rounded-full bg-emerald-50 text-emerald-700 border border-emerald-200">
                {{ $l('Direct to Payment Details', 'Langsung ke Detail Pembayaran') }}
              </span>
            </div>
            <div class="space-y-1.5 text-[11px]">
              <div class="flex items-center justify-between gap-2 px-3 py-1.5 rounded-xl bg-white border border-gray-100">
                <span class="font-bold text-gray-800">1. {{ $l('Maker Creates Payment & Sends Disposition', 'Maker Input Pembayaran & Kirim Disposisi') }}</span>
                <span class="px-2 py-0.5 rounded-full bg-blue-50 text-[#0067AC] font-bold text-[10px] shrink-0">Maker / PIC</span>
              </div>
              <div class="flex items-center justify-between gap-2 px-3 py-1.5 rounded-xl bg-white border border-gray-100">
                <span class="font-bold text-gray-800">2. {{ $l('Payment Details — Item Validation', 'Detail Pembayaran — Validasi Item') }}</span>
                <span class="px-2 py-0.5 rounded-full bg-amber-50 text-amber-800 font-bold text-[10px] shrink-0">Approval 1 L&amp;D</span>
              </div>
              <div class="flex items-center justify-between gap-2 px-3 py-1.5 rounded-xl bg-white border border-gray-100">
                <span class="font-bold text-gray-800">3. {{ $l('Payment Realization — Final Authorization', 'Realisasi Pembayaran — Otorisasi Final') }}</span>
                <span class="px-2 py-0.5 rounded-full bg-emerald-50 text-emerald-700 font-bold text-[10px] shrink-0">Final Kadiv</span>
              </div>
            </div>
          </div>
        </div>

        <div
          class="p-3.5 rounded-2xl border flex items-start gap-2.5 text-xs"
          :class="hasExceededLine ? 'bg-rose-50 border-rose-200 text-rose-900' : 'bg-blue-50/70 border-blue-200 text-[#002855]'"
        >
          <Scale class="w-4 h-4 shrink-0 mt-0.5" :class="hasExceededLine ? 'text-rose-600' : 'text-[#0067AC]'" />
          <p class="leading-relaxed">
            <template v-if="hasExceededLine">
              <strong>{{ $l('Over-Budget Variance Notice:', 'Peringatan Melebihi Pagu:') }}</strong>
              {{ $l('Total payment termins exceed the budget ceiling on one or more components. Submission remains allowed and negative variance is displayed in red parentheses.', 'Total termin melebihi pagu pada satu atau lebih komponen. Pengajuan tetap diperbolehkan dan selisih negatif ditampilkan merah dalam tanda kurung.') }}
            </template>
            <template v-else>
              <strong>{{ $l('Disposition to Payment Details:', 'Disposisi ke Detail Pembayaran:') }}</strong>
              {{ $l('Click "Send Disposition to Approval" to send all payment rows straight into Payment Details for L&D Approval 1 and Payment Realization.', 'Klik "Kirim Disposisi ke Persetujuan" untuk langsung mengirim rincian pembayaran ke daftar Detail Pembayaran agar dapat dilakukan Approval 1 L&D hingga Realisasi Pembayaran.') }}
            </template>
          </p>
        </div>

        <div class="flex flex-wrap items-center justify-between gap-3 pt-3 border-t border-gray-100">
          <button
            type="button"
            @click="emit('back')"
            class="px-5 py-2.5 rounded-full bg-gray-100 hover:bg-gray-200 text-gray-700 font-bold text-xs transition cursor-pointer"
          >
            {{ $t('common.cancel') }}
          </button>

          <div class="flex flex-wrap items-center gap-2.5">
            <button
              type="button"
              @click="submitActiveForm(false)"
              :disabled="submitting || effectiveTotalAmount <= 0"
              class="px-6 py-2.5 rounded-full bg-white hover:bg-gray-50 text-[#002855] border border-gray-300 font-extrabold text-xs shadow-2xs transition flex items-center gap-2 disabled:opacity-50 cursor-pointer"
            >
              <Save class="w-3.5 h-3.5 text-[#0067AC]" />
              <span>{{ submitting ? $l('Saving...', 'Menyimpan...') : $l('Save as Draft', 'Simpan sebagai Draft') }}</span>
            </button>

            <button
              type="button"
              @click="handleRequestApprovalConfirm"
              :disabled="submitting || effectiveTotalAmount <= 0"
              class="px-7 py-2.5 rounded-full bg-[#0067AC] hover:bg-[#00528c] text-white font-extrabold text-xs shadow-sm transition flex items-center gap-2 disabled:opacity-50 cursor-pointer"
            >
              <Send class="w-3.5 h-3.5" />
              <span>{{ $l('Send Disposition to Approval', 'Kirim Disposisi ke Persetujuan') }}</span>
            </button>
          </div>
        </div>
      </div>
    </form>

    <!-- YES / NO CONFIRMATION MODAL FOR SEND DISPOSISI -->
    <div v-if="showSubmitConfirmModal" class="fixed inset-0 z-50 flex items-center justify-center p-4">
      <div class="fixed inset-0 bg-slate-950/70 backdrop-blur-xs" @click="showSubmitConfirmModal = false"></div>
      <div class="relative bg-white rounded-3xl max-w-lg w-full p-6 shadow-2xl border border-gray-100 z-10 space-y-4">
        <div class="flex items-start gap-3">
          <div class="w-10 h-10 rounded-2xl bg-blue-50 text-[#0067AC] flex items-center justify-center shrink-0">
            <Send class="w-5 h-5" />
          </div>
          <div>
            <h3 class="text-base font-extrabold text-gray-900">
              {{ $l('Send Disposition to Payment Details?', 'Kirim Disposisi ke Detail Pembayaran?') }}
            </h3>
            <p class="text-xs text-gray-500 mt-0.5">
              {{ $l('Items will enter Payment Details immediately for L&D Approval 1 and Payment Realization.', 'Setelah dikirim, rincian pembayaran langsung masuk ke Detail Pembayaran untuk proses Validasi L&D (Approval 1) dan Realisasi Pembayaran.') }}
            </p>
          </div>
        </div>

        <div class="p-4 rounded-2xl bg-[#F8FAFC] border border-gray-200 space-y-2 text-xs">
          <div class="flex justify-between">
            <span class="text-gray-500">{{ $l('Total Amount:', 'Total Nominal:') }}</span>
            <span class="font-mono font-extrabold text-[#0067AC]">{{ formatRupiah(effectiveTotalAmount) }}</span>
          </div>
          <div v-if="hasExceededLine" class="pt-1.5 border-t border-gray-200 text-rose-600 font-bold">
            {{ $l('Note: This disposition includes over-budget variance against planned ceiling.', 'Catatan: Disposisi ini memiliki selisih melebihi pagu anggaran.') }}
          </div>
        </div>

        <div class="flex items-center justify-end gap-2.5 pt-2 border-t border-gray-100">
          <button
            type="button"
            @click="showSubmitConfirmModal = false"
            class="px-5 py-2 rounded-full bg-gray-100 hover:bg-gray-200 text-gray-700 font-bold text-xs transition cursor-pointer"
          >
            {{ $l('No, Cancel', 'Tidak, Batal') }}
          </button>
          <button
            type="button"
            @click="submitActiveForm(true)"
            :disabled="submitting"
            class="px-6 py-2 rounded-full bg-[#0067AC] hover:bg-[#00528c] text-white font-extrabold text-xs shadow-sm transition cursor-pointer disabled:opacity-50"
          >
            {{ $l('Yes, Send Disposisi', 'Ya, Kirim Disposisi') }}
          </button>
        </div>
      </div>
    </div>
  </div>
</template>
