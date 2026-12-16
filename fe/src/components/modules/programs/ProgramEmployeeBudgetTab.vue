<script setup>
import { ref, computed, watch, onMounted } from 'vue'
import {
  Users,
  Save,
  RefreshCw,
  CheckCircle2,
  AlertCircle,
  X,
  Copy,
  Download,
  Upload,
  FileSpreadsheet,
  AlertTriangle,
  Building2,
  Plus,
  Trash2,
  Table2
} from 'lucide-vue-next'
import apiClient from '@/api/client'
import AppNumberInput from '@/components/AppNumberInput.vue'
import { useI18n } from '@/i18n'
import { useConfirm } from '@/composables/useConfirm'

const { l, locale } = useI18n()
const { confirmAction } = useConfirm()

const props = defineProps({
  programId: {
    type: [Number, String],
    required: true
  },
  refreshKey: {
    type: [Number, String],
    default: 0
  }
})

const emit = defineEmits(['budget-updated'])

const loading = ref(true)
const saving = ref(false)
const feedback = ref({ type: '', message: '' })

const programCode = ref('')
const schema = ref([]) // [{ key, label_en, label_id, is_custom, program_budget_item_id }]
const classes = ref([])
const karyawans = ref([])
const matrixRows = ref([]) // Unified rows shared seamlessly across Overview, Payment via PIC, and Reimburse Mandiri
const summary = ref({
  bulky_total: 0,
  employee_total: 0,
  grand_total: 0,
  per_key: {}
})

const bulkyEditedInTab = ref(false)
const hadBulkyRowsOnLoad = ref(false)

// 3 Clear Tabs (without Item column or SS2 labels):
// 1. OVERVIEW -> All rows editable & addable in Excel table format
// 2. VENDOR   -> Only rows allocated to Payment via PIC / Vendor (BULKY)
// 3. EMPLOYEE -> Only rows allocated to Reimburse Mandiri (EMPLOYEE)
const activeSubTab = ref('OVERVIEW') // 'OVERVIEW' | 'VENDOR' | 'EMPLOYEE'
const selectedClassId = ref('ALL')
const searchKeyword = ref('')
const quickFillKey = ref('')
const quickFillAmount = ref(0)

function formatRupiah(num) {
  return new Intl.NumberFormat('id-ID', {
    style: 'currency',
    currency: 'IDR',
    maximumFractionDigits: 0
  }).format(Number(num || 0))
}

function colLabel(col) {
  return locale.value === 'en' ? col.label_en : col.label_id
}

function emptyBudgetsMap() {
  const map = {}
  schema.value.forEach(c => {
    map[c.key] = 0
  })
  return map
}

function normalizeBudgetsMap(rawBudgets) {
  const map = emptyBudgetsMap()
  if (rawBudgets && typeof rawBudgets === 'object') {
    schema.value.forEach(c => {
      map[c.key] = Number(rawBudgets[c.key] || 0)
    })
  }
  return map
}

function buildUnifiedRowsFromResponse(data) {
  const rows = []
  const clsMap = {}
  ;(data.classes || []).forEach(c => {
    clsMap[c.id] = c
  })

  // 1. Non-enrollment Vendor / PIC rows (BULKY) at top
  ;(data.bulky_allocations || []).forEach(b => {
    rows.push({
      uid: `bulky::${b.payee_key}`,
      payee_key: b.payee_key,
      is_enrollment: false,
      class_enrollment_id: null,
      training_class_id: b.training_class_id || null,
      class_code: b.class_code || clsMap[b.training_class_id]?.class_code || '-',
      karyawan_id: b.karyawan_id || null,
      nik: b.nik || '',
      employee_name: b.employee_name || 'To Be Discuss',
      role_type: b.role_type || 'PIC_VENDOR',
      allocation_scope: 'BULKY',
      position: b.position && b.position !== '-' ? b.position : '',
      placement: b.placement && b.placement !== '-' ? b.placement : '',
      grade: b.grade && b.grade !== '-' ? b.grade : '',
      budgets: normalizeBudgetsMap(b.budgets)
    })
  })

  // 2. Non-enrollment Employee rows (e.g. Internal Facilitators / Staff)
  ;(data.internal_facilitators || []).forEach(f => {
    rows.push({
      uid: `emp_fac::${f.payee_key}`,
      payee_key: f.payee_key,
      is_enrollment: false,
      class_enrollment_id: null,
      training_class_id: f.training_class_id || null,
      class_code: f.class_code || clsMap[f.training_class_id]?.class_code || '-',
      karyawan_id: f.karyawan_id || null,
      nik: f.nik || '',
      employee_name: f.employee_name || '',
      role_type: f.role_type || 'INTERNAL_FACILITATOR',
      allocation_scope: 'EMPLOYEE',
      position: f.position && f.position !== '-' ? f.position : '',
      placement: f.placement && bPlacementOrEmpty(f.placement),
      grade: f.grade && f.grade !== '-' ? f.grade : '',
      budgets: normalizeBudgetsMap(f.budgets)
    })
  })

  // 3. Enrolled Class Participants (can be Reimburse Mandiri OR Payment via PIC)
  ;(data.classes || []).forEach(cls => {
    ;(cls.enrollments || []).forEach(enroll => {
      const scope = enroll.allocation_scope === 'BULKY' ? 'BULKY' : 'EMPLOYEE'
      rows.push({
        uid: `enroll::${enroll.class_enrollment_id}`,
        payee_key: `enroll:${enroll.class_enrollment_id}`,
        is_enrollment: true,
        class_enrollment_id: enroll.class_enrollment_id,
        training_class_id: cls.id,
        class_code: cls.class_code || '-',
        karyawan_id: null,
        nik: enroll.nik || '',
        employee_name: enroll.participant_name || '',
        role_type: scope === 'BULKY' ? 'PIC_VENDOR' : 'PARTICIPANT',
        allocation_scope: scope,
        position: enroll.position || '',
        placement: enroll.placement || '',
        grade: enroll.grade || '',
        budgets: normalizeBudgetsMap(scope === 'BULKY' ? enroll.bulky_budgets : enroll.budgets)
      })
    })
  })

  return rows
}

function bPlacementOrEmpty(val) {
  return val && val !== '-' ? val : ''
}

async function fetchEmployeeBudgets() {
  loading.value = true
  try {
    const { data } = await apiClient.get(`/programs/${props.programId}/employee-budgets`)
    programCode.value = data.program_code || ''
    schema.value = data.schema || []
    classes.value = data.classes || []
    karyawans.value = data.karyawans || []
    summary.value = data.summary || summary.value
    matrixRows.value = buildUnifiedRowsFromResponse(data)
    hadBulkyRowsOnLoad.value = (data.bulky_allocations || []).length > 0 || matrixRows.value.some(r => r.allocation_scope === 'BULKY')
    bulkyEditedInTab.value = false
    if (!quickFillKey.value && schema.value.length > 0) {
      quickFillKey.value = schema.value[0].key
    }
  } catch (err) {
    feedback.value = {
      type: 'error',
      message: err.response?.data?.message || l('Failed to load budget allocation matrix.', 'Gagal memuat matriks anggaran.')
    }
  } finally {
    loading.value = false
  }
}

watch(
  () => [props.programId, props.refreshKey],
  () => {
    if (props.programId) {
      fetchEmployeeBudgets()
    }
  }
)

const visibleRows = computed(() => {
  let rows = matrixRows.value

  if (activeSubTab.value === 'VENDOR') {
    rows = rows.filter(r => r.allocation_scope === 'BULKY')
  } else if (activeSubTab.value === 'EMPLOYEE') {
    rows = rows.filter(r => r.allocation_scope === 'EMPLOYEE')
  }

  if (selectedClassId.value !== 'ALL') {
    rows = rows.filter(r => Number(r.training_class_id) === Number(selectedClassId.value))
  }

  const q = searchKeyword.value.trim().toLowerCase()
  if (q) {
    rows = rows.filter(r =>
      String(r.nik || '').toLowerCase().includes(q) ||
      String(r.employee_name || '').toLowerCase().includes(q) ||
      String(r.position || '').toLowerCase().includes(q) ||
      String(r.placement || '').toLowerCase().includes(q) ||
      String(r.class_code || '').toLowerCase().includes(q)
    )
  }

  return rows
})

const employeeRowsAll = computed(() => matrixRows.value.filter(r => r.allocation_scope === 'EMPLOYEE'))
const vendorRowsAll = computed(() => matrixRows.value.filter(r => r.allocation_scope === 'BULKY'))

function getRowTotal(row) {
  return schema.value.reduce((acc, col) => acc + Number(row.budgets?.[col.key] || 0), 0)
}

const liveEmployeeTotal = computed(() =>
  employeeRowsAll.value.reduce((acc, r) => acc + getRowTotal(r), 0)
)

const liveVendorRowsTotal = computed(() =>
  vendorRowsAll.value.reduce((acc, r) => acc + getRowTotal(r), 0)
)

const effectiveBulkyTotal = computed(() => {
  if (bulkyEditedInTab.value || hadBulkyRowsOnLoad.value || vendorRowsAll.value.length > 0) {
    return liveVendorRowsTotal.value
  }
  return Number(summary.value.bulky_total || 0)
})

const unitemizedTab1BulkyGap = computed(() => {
  const sBulky = Number(summary.value.bulky_total || 0)
  return !bulkyEditedInTab.value && vendorRowsAll.value.length === 0 && sBulky > 0 ? sBulky : 0
})

const liveCombinedGrandTotal = computed(() => effectiveBulkyTotal.value + liveEmployeeTotal.value)

function getVisibleColumnSum(colKey) {
  return visibleRows.value.reduce((acc, r) => acc + Number(r.budgets?.[colKey] || 0), 0)
}

const visibleGrandTotal = computed(() =>
  visibleRows.value.reduce((acc, r) => acc + getRowTotal(r), 0)
)

function addMatrixRow(defaultScope = null) {
  const defClass = classes.value[0] || null
  const scope = defaultScope || (activeSubTab.value === 'EMPLOYEE' ? 'EMPLOYEE' : 'BULKY')
  const payeeKey = `manual_${Date.now()}_${Math.random().toString(36).slice(2, 7)}`

  const newRow = {
    uid: `manual::${payeeKey}`,
    payee_key: payeeKey,
    is_enrollment: false,
    class_enrollment_id: null,
    training_class_id: defClass?.id || null,
    class_code: defClass?.class_code || '-',
    karyawan_id: null,
    nik: scope === 'BULKY' ? 'To Be Discuss' : '',
    employee_name: scope === 'BULKY' ? 'To Be Discuss' : '',
    role_type: scope === 'EMPLOYEE' ? 'INTERNAL_FACILITATOR' : 'PIC_VENDOR',
    allocation_scope: scope,
    position: '',
    placement: '',
    grade: '',
    budgets: emptyBudgetsMap()
  }

  if (newRow.allocation_scope === 'BULKY') {
    bulkyEditedInTab.value = true
  }
  matrixRows.value.unshift(newRow)
}

function removeMatrixRow(row) {
  if (row.is_enrollment) {
    schema.value.forEach(col => {
      row.budgets[col.key] = 0
    })
    if (row.allocation_scope === 'BULKY') {
      bulkyEditedInTab.value = true
    }
    return
  }
  if (row.allocation_scope === 'BULKY') {
    bulkyEditedInTab.value = true
  }
  const idx = matrixRows.value.findIndex(r => r.uid === row.uid)
  if (idx >= 0) {
    matrixRows.value.splice(idx, 1)
  }
}

function findMasterKaryawanByNik(nikRaw) {
  const clean = String(nikRaw || '').trim().toLowerCase()
  if (!clean || ['-', 'tbd', 'to be discuss', 'to be discussed', 'tobediscuss', 'facilitator', 'fasilitator', 'pic', 'vendor', 'external', 'n/a'].includes(clean)) {
    return null
  }
  return karyawans.value.find(k => String(k.nik || '').trim().toLowerCase() === clean) || null
}

function onRowNikInput(row) {
  if (row.is_enrollment) return
  const kar = findMasterKaryawanByNik(row.nik)
  if (kar) {
    row.karyawan_id = kar.karyawan_id
    row.nik = kar.nik
    row.employee_name = kar.nama
    row.position = kar.jabatan || ''
    row.placement = kar.kantor_cabang || ''
    row.grade = kar.golongan || ''
  } else {
    row.karyawan_id = null
    if (!String(row.employee_name || '').trim()) {
      row.employee_name = 'To Be Discuss'
    }
  }
}

function onRowClassChange(row, newClassId) {
  row.training_class_id = newClassId ? Number(newClassId) : null
  const cls = classes.value.find(c => Number(c.id) === Number(newClassId))
  row.class_code = cls?.class_code || '-'
}

function onRowScopeChange(row, newScope) {
  row.allocation_scope = newScope
  row.role_type = newScope === 'BULKY' ? 'PIC_VENDOR' : (row.is_enrollment ? 'PARTICIPANT' : 'INTERNAL_FACILITATOR')
  bulkyEditedInTab.value = true
}

function onBudgetCellChanged() {
  bulkyEditedInTab.value = true
}

function applyQuickFillToVisible() {
  if (!quickFillKey.value) return
  const amt = Number(quickFillAmount.value || 0)
  visibleRows.value.forEach(row => {
    if (!row.budgets) row.budgets = {}
    row.budgets[quickFillKey.value] = amt
    if (row.allocation_scope === 'BULKY') {
      bulkyEditedInTab.value = true
    }
  })
}

async function saveEmployeeBudgets() {
  // Validate non-enrollment EMPLOYEE (Reimburse Mandiri) rows MUST exist in Master Karyawan
  const invalidEmpRow = matrixRows.value.find(r => !r.is_enrollment && r.allocation_scope === 'EMPLOYEE' && !findMasterKaryawanByNik(r.nik))
  if (invalidEmpRow) {
    feedback.value = {
      type: 'error',
      message: l(
        `Row "${invalidEmpRow.employee_name || invalidEmpRow.nik || '-'}" uses Reimburse Mandiri and MUST have a valid active NIK from Master Karyawan (or switch to Payment via PIC / Vendor).`,
        `Baris "${invalidEmpRow.employee_name || invalidEmpRow.nik || '-'}" memakai Reimburse Mandiri dan WAJIB memiliki NIK aktif dari Master Karyawan (atau ubah metodenya ke Payment via PIC / Vendor).`
      )
    }
    return
  }

  const ok = await confirmAction({
    title: l('Save Budget Allocation?', 'Simpan Alokasi Budget?'),
    message: l('Are you sure you want to save all budget rows and update Program RAB?', 'Apakah Anda yakin ingin menyimpan seluruh rincian budget dan memperbarui RAB Program?'),
    confirmText: l('Yes, Save', 'Ya, Simpan')
  })
  if (!ok) return

  saving.value = true
  feedback.value = { type: '', message: '' }

  try {
    const enrollRows = matrixRows.value
      .filter(r => r.is_enrollment && r.class_enrollment_id)
      .map(r => ({
        class_enrollment_id: r.class_enrollment_id,
        allocation_scope: r.allocation_scope || 'EMPLOYEE',
        budgets: r.budgets || {}
      }))

    const intFacRows = matrixRows.value
      .filter(r => !r.is_enrollment && r.allocation_scope === 'EMPLOYEE')
      .map(r => ({
        payee_key: r.payee_key,
        training_class_id: r.training_class_id || null,
        karyawan_id: r.karyawan_id || null,
        nik: r.nik || null,
        employee_name: String(r.employee_name || '').trim() || 'Karyawan',
        role_type: 'INTERNAL_FACILITATOR',
        position: r.position || null,
        placement: r.placement || null,
        grade: r.grade || null,
        notes: 'Reimburse Mandiri',
        budgets: r.budgets || {}
      }))

    const bulkyRows = matrixRows.value
      .filter(r => !r.is_enrollment && r.allocation_scope === 'BULKY')
      .map(r => ({
        payee_key: r.payee_key,
        training_class_id: r.training_class_id || null,
        karyawan_id: r.karyawan_id || null,
        nik: r.nik || null,
        employee_name: String(r.employee_name || '').trim() || 'To Be Discuss',
        role_type: 'PIC_VENDOR',
        position: r.position || null,
        placement: r.placement || null,
        grade: r.grade || null,
        notes: 'Payment via PIC',
        budgets: r.budgets || {}
      }))

    const enrollBulkyCount = enrollRows.filter(r => r.allocation_scope === 'BULKY').length
    const shouldSyncBulky = bulkyEditedInTab.value || hadBulkyRowsOnLoad.value || bulkyRows.length > 0 || enrollBulkyCount > 0

    const { data } = await apiClient.put(`/programs/${props.programId}/employee-budgets`, {
      rows: enrollRows,
      internal_facilitator_rows: intFacRows,
      bulky_rows: bulkyRows,
      sync_non_enrollment_rows: true,
      sync_bulky_totals: shouldSyncBulky
    })

    programCode.value = data.program_code || programCode.value
    schema.value = data.schema || schema.value
    classes.value = data.classes || classes.value
    karyawans.value = data.karyawans || karyawans.value
    summary.value = data.summary || summary.value
    matrixRows.value = buildUnifiedRowsFromResponse(data)
    hadBulkyRowsOnLoad.value = (data.bulky_allocations || []).length > 0 || matrixRows.value.some(r => r.allocation_scope === 'BULKY')
    bulkyEditedInTab.value = false

    feedback.value = {
      type: 'success',
      message: data.message || l('All budget rows saved and synced to Program RAB.', 'Seluruh rincian budget berhasil disimpan & tersinkron ke RAB Program.')
    }

    emit('budget-updated', {
      program: data.program || null,
      summary: data.summary || null
    })
  } catch (err) {
    feedback.value = {
      type: 'error',
      message: err.response?.data?.message || l('Failed to save budget matrix.', 'Gagal menyimpan matriks budget.')
    }
  } finally {
    saving.value = false
  }
}

async function exportCurrentMatrixXlsx() {
  const XLSX = await import('xlsx')
  const header = [
    'Class ID',
    'Program ID',
    'NIK',
    'Name',
    'Position',
    'Placement',
    'Grade',
    'Payment Method',
    ...schema.value.map(c => colLabel(c)),
    'Total'
  ]
  const dataRows = visibleRows.value.map(r => [
    r.class_code || '-',
    programCode.value || '',
    r.nik || '',
    r.employee_name || 'To Be Discuss',
    r.position || '',
    r.placement || '',
    r.grade || '',
    r.allocation_scope === 'BULKY' ? 'Payment via PIC' : 'Reimburse Mandiri',
    ...schema.value.map(c => Number(r.budgets?.[c.key] || 0)),
    getRowTotal(r)
  ])
  const wb = XLSX.utils.book_new()
  const ws = XLSX.utils.aoa_to_sheet([header, ...dataRows])
  XLSX.utils.book_append_sheet(wb, ws, 'Budget Allocation')
  XLSX.writeFile(wb, `Budget_${activeSubTab.value}_${programCode.value || 'Program'}.xlsx`)
}

// =========================================================================
// IMPORT #2: EXCEL BUDGET IMPORT (Reimburse Mandiri vs Payment via PIC)
// =========================================================================
const budgetImportInputRef = ref(null)
const showBudgetImportModal = ref(false)
const budgetImportLoading = ref(false)
const budgetImportCommitting = ref(false)
const budgetImportFileName = ref('')
const budgetImportError = ref('')
const budgetImportRawRows = ref([])
const budgetImportPreview = ref(null)
const budgetImportStrategy = ref('replace')
const budgetMealsPackageTarget = ref('budget_meals')
const budgetAutoEnrollMissing = ref(true)
const budgetRowOverrides = ref({})
const budgetImportFilter = ref('ALL')

function normExcelKey(k) {
  return String(k || '').toLowerCase().replace(/[^a-z0-9]/g, '')
}

function parseExcelMoney(val) {
  if (val === null || val === undefined || val === '') return 0
  if (typeof val === 'number') return Number.isFinite(val) ? val : 0
  const cleaned = String(val).replace(/rp|\s/gi, '').replace(/\./g, '').replace(/,/g, '.')
  const num = parseFloat(cleaned)
  return Number.isFinite(num) ? num : 0
}

function mapNormalizedHeaderToBudgetKey(normKey) {
  const direct = {
    feefacilitator: 'budget_fee_facilitator',
    facilitatorfee: 'budget_fee_facilitator',
    honorariumfasilitator: 'budget_fee_facilitator',
    meals: 'budget_meals',
    mealsrefreshments: 'budget_meals',
    konsumsi: 'budget_meals',
    konsumsihidangan: 'budget_meals',
    meetingpackage: 'budget_meeting_package',
    paketruangpertemuan: 'budget_meeting_package',
    mealsmeetingpackage: 'meals_meeting_package',
    hotelroom: 'budget_hotel',
    hotel: 'budget_hotel',
    hotelaccommodation: 'budget_hotel',
    penginapan: 'budget_hotel',
    transportation: 'budget_transportation',
    transportasi: 'budget_transportation',
    businesstripallowance: 'budget_business_trip',
    businesstrip: 'budget_business_trip',
    uanghariandinas: 'budget_business_trip',
    reward: 'budget_reward',
    participantrewards: 'budget_reward',
    apresiasipeserta: 'budget_reward',
    material: 'budget_material',
    trainingmaterials: 'budget_material',
    modulmateri: 'budget_material',
    internet: 'budget_internet',
    internetconnectivity: 'budget_internet',
    koneksiinternet: 'budget_internet',
    others: 'budget_miscellaneous',
    other: 'budget_miscellaneous',
    miscellaneous: 'budget_miscellaneous',
    biayalainlain: 'budget_miscellaneous'
  }
  if (direct[normKey]) return direct[normKey]

  const customCol = schema.value.find(c =>
    c.is_custom && (
      normExcelKey(c.label_en) === normKey ||
      normExcelKey(c.label_id) === normKey ||
      normExcelKey(c.key) === normKey
    )
  )
  return customCol ? customCol.key : null
}

async function downloadBudgetTemplateXlsx() {
  const XLSX = await import('xlsx')
  const firstClass = classes.value[0]
  const clsCode = firstClass?.class_code || 'CLS-2026-B1'
  const progCode = programCode.value || ''

  const customCols = schema.value.filter(c => c.is_custom)
  const header = [
    'Class ID',
    'Program ID',
    'NIK',
    'Name',
    'Position',
    'Placement',
    'Grade',
    'Payment Method',
    'Fee Facilitator',
    'Meals',
    'Meeting Package',
    'Hotel Room',
    'Transportation',
    'Business Trip Allowance',
    'Reward',
    'Material',
    'Internet',
    'Others',
    ...customCols.map(c => colLabel(c))
  ]

  const sampleCustomZeros = customCols.map(() => 0)
  const rows = [
    [clsCode, progCode, 'To Be Discuss', 'To Be Discuss', 'External Vendor / Trainer', 'External', '-', 'Payment via PIC', 50000000, 0, 500000, 400000, 0, 0, 0, 0, 0, 0, ...sampleCustomZeros],
    [clsCode, progCode, '', 'To Be Discuss (Akomodasi PIC)', 'Vendor / Panitia', 'Kantor Pusat', '-', 'Payment via PIC', 0, 100000, 1500000, 400000, 0, 0, 0, 0, 0, 0, ...sampleCustomZeros]
  ]

  const enrolledSamples = []
  classes.value.forEach(c => {
    ;(c.enrollments || []).slice(0, 3).forEach(e => {
      enrolledSamples.push({ classCode: c.class_code || clsCode, e })
    })
  })

  if (enrolledSamples.length > 0) {
    enrolledSamples.forEach(({ classCode, e }) => {
      rows.push([
        classCode, progCode, e.nik || '', e.participant_name || '',
        e.position || '', e.placement || '', e.grade || '', 'Reimburse Mandiri',
        0, 100000, 0, 400000, 150000, 0, 0, 0, 0, 0, ...sampleCustomZeros
      ])
    })
  } else {
    rows.push([clsCode, progCode, 'BWS-2024-001', 'Contoh Pegawai 1', 'Staff', 'KC Jakarta', 'B', 'Reimburse Mandiri', 0, 100000, 0, 400000, 0, 0, 0, 0, 0, 0, ...sampleCustomZeros])
  }

  const wb = XLSX.utils.book_new()
  const ws = XLSX.utils.aoa_to_sheet([header, ...rows])
  ws['!cols'] = [
    { wch: 20 }, { wch: 14 }, { wch: 16 }, { wch: 28 }, { wch: 22 },
    { wch: 20 }, { wch: 8 }, { wch: 20 }, { wch: 16 }, { wch: 12 },
    { wch: 16 }, { wch: 14 }, { wch: 14 }, { wch: 20 }, { wch: 12 },
    { wch: 12 }, { wch: 12 }, { wch: 12 }, ...customCols.map(() => ({ wch: 16 }))
  ]
  XLSX.utils.book_append_sheet(wb, ws, 'Budget Excel Template')

  const guideRows = [
    ['Kolom Payment Method', 'Ketentuan'],
    ['Reimburse Mandiri', 'Wajib memakai NIK pegawai aktif yang terdaftar di Master Karyawan. Nama, Jabatan, Placement, Grade otomatis ditarik dari Master Karyawan.'],
    ['Payment via PIC', 'Untuk anggaran vendor / PIC / fasilitator eksternal (boleh isi NIK "To Be Discuss" atau nama "To Be Discuss" jika belum ditentukan).']
  ]
  const wsGuide = XLSX.utils.aoa_to_sheet(guideRows)
  wsGuide['!cols'] = [{ wch: 28 }, { wch: 90 }]
  XLSX.utils.book_append_sheet(wb, wsGuide, 'Panduan Import')

  XLSX.writeFile(wb, `Template_Budget_${programCode.value || 'Program'}.xlsx`)
}

async function runBudgetPreviewRequest() {
  if (budgetImportRawRows.value.length === 0) return
  budgetImportLoading.value = true
  budgetImportError.value = ''
  try {
    const { data } = await apiClient.post(`/programs/${props.programId}/import-budgets`, {
      mode: 'preview',
      replace_strategy: budgetImportStrategy.value,
      meals_package_target: budgetMealsPackageTarget.value,
      auto_enroll_missing: budgetAutoEnrollMissing.value,
      row_overrides: budgetRowOverrides.value,
      rows: budgetImportRawRows.value
    })
    budgetImportPreview.value = data
  } catch (err) {
    budgetImportError.value = err.response?.data?.message || l('Failed to preview Excel budget.', 'Gagal memproses pratinjau Excel budget.')
  } finally {
    budgetImportLoading.value = false
  }
}

async function handleBudgetImportFileChange(e) {
  const file = e.target?.files?.[0]
  if (!file) return
  budgetImportFileName.value = file.name
  budgetImportError.value = ''
  budgetImportPreview.value = null
  budgetImportRawRows.value = []
  budgetRowOverrides.value = {}
  budgetImportFilter.value = 'ALL'
  showBudgetImportModal.value = true
  budgetImportLoading.value = true

  try {
    const XLSX = await import('xlsx')
    const buf = await file.arrayBuffer()
    const wb = XLSX.read(buf, { type: 'array' })
    const sheet = wb.Sheets[wb.SheetNames[0]]

    const aoa = XLSX.utils.sheet_to_json(sheet, { header: 1, defval: '' })
    let headerIdx = 0
    for (let i = 0; i < Math.min(aoa.length, 15); i++) {
      const rowStrs = (aoa[i] || []).map(c => normExcelKey(c))
      if (rowStrs.includes('nik') && (rowStrs.includes('name') || rowStrs.includes('nama') || rowStrs.includes('paymentmethod') || rowStrs.includes('item'))) {
        headerIdx = i
        break
      }
    }

    const headerCells = (aoa[headerIdx] || []).map(h => String(h || '').trim())
    const parsed = []

    for (let r = headerIdx + 1; r < aoa.length; r++) {
      const rowArr = aoa[r] || []
      const normObj = {}
      const amounts = {}

      headerCells.forEach((hdr, cIdx) => {
        if (!hdr) return
        const nk = normExcelKey(hdr)
        normObj[nk] = rowArr[cIdx]
        const mappedKey = mapNormalizedHeaderToBudgetKey(nk)
        if (mappedKey) {
          const val = parseExcelMoney(rowArr[cIdx])
          if (val > 0) {
            amounts[mappedKey] = (amounts[mappedKey] || 0) + val
          }
        }
      })

      const classCode = String(normObj.classid ?? normObj.classcode ?? normObj.kodekelas ?? normObj.batch ?? '').trim()
      const programCodeCell = String(normObj.programid ?? normObj.programcode ?? normObj.kodeprogram ?? '').trim()
      const nik = String(normObj.nik ?? normObj.nip ?? normObj.employeeid ?? '').trim()
      const name = String(normObj.name ?? normObj.nama ?? normObj.namakaryawan ?? '').trim()
      const item = String(normObj.item ?? normObj.role ?? normObj.peran ?? '').trim()
      const paymentMethod = String(normObj.paymentmethod ?? normObj.metodepembayaran ?? normObj.metode ?? normObj.routing ?? normObj.allocationscope ?? '').trim()
      const position = String(normObj.position ?? normObj.jabatan ?? '').trim()
      const placement = String(normObj.placement ?? normObj.penempatan ?? normObj.kantorcabang ?? normObj.branch ?? '').trim()
      const grade = String(normObj.grade ?? normObj.golongan ?? '').trim()

      const hasAnyAmount = Object.values(amounts).some(v => v > 0)
      if (!nik && !name && !item && !paymentMethod && !hasAnyAmount) continue

      parsed.push({
        row_no: r + 1,
        row_key: `r_${r + 1}`,
        class_code: classCode,
        program_code: programCodeCell,
        nik,
        name,
        item,
        payment_method: paymentMethod,
        position,
        placement,
        grade,
        amounts
      })
    }

    if (parsed.length === 0) {
      budgetImportError.value = l(
        'No valid budget rows found. Make sure header columns match the Excel budget template.',
        'Tidak ada baris budget valid ditemukan. Pastikan kolom header sesuai templat Excel budget.'
      )
      budgetImportLoading.value = false
      return
    }

    budgetImportRawRows.value = parsed
    await runBudgetPreviewRequest()
  } catch (err) {
    budgetImportError.value = err.message || l('Failed to parse Budget Excel file.', 'Gagal membaca file Excel Budget.')
    budgetImportLoading.value = false
  } finally {
    if (e.target) e.target.value = ''
  }
}

function onRowScopeOverrideChange(rowKey, scope) {
  budgetRowOverrides.value = {
    ...budgetRowOverrides.value,
    [rowKey]: scope
  }
  runBudgetPreviewRequest()
}

const filteredBudgetPreviewRows = computed(() => {
  const rows = budgetImportPreview.value?.rows_preview || []
  if (budgetImportFilter.value === 'REJECTED') return rows.filter(r => r.status === 'REJECTED')
  if (budgetImportFilter.value === 'EMPLOYEE') return rows.filter(r => r.status === 'VALID' && r.allocation_scope === 'EMPLOYEE')
  if (budgetImportFilter.value === 'BULKY') return rows.filter(r => r.status === 'VALID' && r.allocation_scope === 'BULKY')
  return rows
})

function formatBreakdownTags(amountsMap) {
  if (!amountsMap) return []
  return Object.entries(amountsMap)
    .filter(([, v]) => Number(v) > 0)
    .map(([k, v]) => {
      const col = schema.value.find(c => c.key === k)
      return `${col ? colLabel(col) : k}: ${formatRupiah(v)}`
    })
}

async function commitBudgetImport() {
  if (!budgetImportPreview.value || budgetImportRawRows.value.length === 0) return
  const s = budgetImportPreview.value.summary || {}
  if ((s.valid_rows || 0) === 0) {
    budgetImportError.value = l('No valid rows to import.', 'Tidak ada baris valid untuk di-import.')
    return
  }

  const hasRejected = Number(s.rejected_rows || 0) > 0
  const ok = await confirmAction({
    title: hasRejected
      ? l('Proceed Import Valid Budget Rows?', 'Lanjutkan Import Budget Valid?')
      : l('Confirm Import Budget Excel?', 'Konfirmasi Import Excel Budget?'),
    message: hasRejected
      ? l(
          `${s.rejected_rows} row(s) are invalid (not in Master Karyawan / mismatch) and will be rejected. Apply ${s.valid_rows} valid row(s) (Reimburse Mandiri: ${formatRupiah(s.employee_total)}, Payment via PIC: ${formatRupiah(s.bulky_total)})?`,
          `${s.rejected_rows} baris ditolak (NIK tidak di Master Karyawan / tidak sesuai) dan akan dilewati. Terapkan ${s.valid_rows} baris valid (Reimburse Mandiri: ${formatRupiah(s.employee_total)}, Payment via PIC: ${formatRupiah(s.bulky_total)})?`
        )
      : l(
          `Apply ${s.valid_rows} budget row(s) (Reimburse Mandiri: ${formatRupiah(s.employee_total)}, Payment via PIC: ${formatRupiah(s.bulky_total)})?`,
          `Terapkan ${s.valid_rows} baris anggaran (Reimburse Mandiri: ${formatRupiah(s.employee_total)}, Payment via PIC: ${formatRupiah(s.bulky_total)})?`
        ),
    confirmText: l('Yes, Apply Budget Import', 'Ya, Terapkan Budget'),
    cancelText: l('No, Cancel', 'Tidak, Batal')
  })
  if (!ok) return

  budgetImportCommitting.value = true
  budgetImportError.value = ''
  try {
    const { data } = await apiClient.post(`/programs/${props.programId}/import-budgets`, {
      mode: 'commit',
      replace_strategy: budgetImportStrategy.value,
      meals_package_target: budgetMealsPackageTarget.value,
      auto_enroll_missing: budgetAutoEnrollMissing.value,
      row_overrides: budgetRowOverrides.value,
      rows: budgetImportRawRows.value
    })
    programCode.value = data.program_code || programCode.value
    schema.value = data.schema || schema.value
    classes.value = data.classes || classes.value
    karyawans.value = data.karyawans || karyawans.value
    summary.value = data.summary || summary.value
    matrixRows.value = buildUnifiedRowsFromResponse(data)
    hadBulkyRowsOnLoad.value = (data.bulky_allocations || []).length > 0 || matrixRows.value.some(r => r.allocation_scope === 'BULKY')
    bulkyEditedInTab.value = false
    showBudgetImportModal.value = false

    feedback.value = {
      type: 'success',
      message: data.message || l('Budget Excel imported and synchronized to Overview, Payment via PIC, and Reimburse Mandiri tabs.', 'Excel budget berhasil di-import ke tab Overview, Payment via PIC, dan Reimburse Mandiri.')
    }

    emit('budget-updated', {
      program: data.program || null,
      summary: data.summary || null
    })
  } catch (err) {
    budgetImportError.value = err.response?.data?.message || l('Failed to commit budget import.', 'Gagal menyimpan hasil import budget.')
  } finally {
    budgetImportCommitting.value = false
  }
}

onMounted(() => {
  fetchEmployeeBudgets()
})
</script>

<template>
  <div class="space-y-5">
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
      <button type="button" @click="feedback = { type: '', message: '' }" class="cursor-pointer"><X class="w-4 h-4" /></button>
    </div>

    <!-- Top Summary Cards -->
    <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
      <div class="bg-white rounded-2xl p-4 border border-amber-200 shadow-2xs">
        <p class="text-[11px] font-bold uppercase text-amber-800">{{ $l('Payment via PIC / Vendor (BULKY)', 'Payment via PIC / Vendor (BULKY)') }}</p>
        <p class="text-xl font-extrabold font-mono text-amber-900 mt-1">{{ formatRupiah(effectiveBulkyTotal) }}</p>
        <p class="text-[10px] text-gray-500 mt-0.5">{{ vendorRowsAll.length }} {{ $l('rows paid by PIC / Company to Vendor', 'baris dibayarkan PIC / Perusahaan ke Vendor') }}</p>
      </div>

      <div class="bg-white rounded-2xl p-4 border border-emerald-200 shadow-2xs">
        <p class="text-[11px] font-bold uppercase text-emerald-700">{{ $l('Reimburse Mandiri (EMPLOYEE)', 'Reimburse Mandiri (EMPLOYEE)') }}</p>
        <p class="text-xl font-extrabold font-mono text-emerald-700 mt-1">{{ formatRupiah(liveEmployeeTotal) }}</p>
        <p class="text-[10px] text-gray-500 mt-0.5">{{ employeeRowsAll.length }} {{ $l('employee rows claimable via Reimburse Mandiri', 'baris karyawan untuk klaim Reimburse Mandiri') }}</p>
      </div>

      <div class="bg-[#EBF4FC] rounded-2xl p-4 border border-blue-300 shadow-2xs">
        <p class="text-[11px] font-bold uppercase text-[#002855]">{{ $l('Total Program Budget (RAB)', 'Total Budget Program (RAB)') }}</p>
        <p class="text-xl font-extrabold font-mono text-[#002855] mt-1">{{ formatRupiah(liveCombinedGrandTotal) }}</p>
        <p class="text-[10px] text-[#0067AC] font-semibold mt-0.5">{{ $l('Auto-synced between Overview, Vendor, Employee & RAB Tab 1', 'Tersinkron otomatis ke Overview, Vendor, Karyawan & RAB Tab 1') }}</p>
      </div>
    </div>

    <!-- 3-Tab Header + Action Toolbar -->
    <div class="bg-white rounded-3xl p-5 border border-gray-200/80 shadow-2xs space-y-4">
      <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-3 pb-4 border-b border-gray-100">
        <!-- 3 TABS: 1. Overview, 2. Budget Vendor / Payment via PIC, 3. Budget Karyawan / Reimburse Mandiri -->
        <div class="flex flex-wrap items-center gap-1.5 p-1 bg-gray-100 rounded-2xl text-xs font-bold self-start">
          <button
            type="button"
            @click="activeSubTab = 'OVERVIEW'"
            class="px-4 py-2 rounded-xl transition cursor-pointer flex items-center gap-1.5"
            :class="activeSubTab === 'OVERVIEW' ? 'bg-[#0067AC] text-white shadow-xs' : 'text-gray-600 hover:text-gray-900'"
          >
            <Table2 class="w-3.5 h-3.5" />
            <span>{{ $l('Overview', 'Overview') }}</span>
            <span
              class="px-1.5 py-0.5 rounded-full text-[10px] font-mono"
              :class="activeSubTab === 'OVERVIEW' ? 'bg-white/20 text-white' : 'bg-white text-gray-700'"
            >
              {{ matrixRows.length }}
            </span>
          </button>

          <button
            type="button"
            @click="activeSubTab = 'VENDOR'"
            class="px-4 py-2 rounded-xl transition cursor-pointer flex items-center gap-1.5"
            :class="activeSubTab === 'VENDOR' ? 'bg-amber-600 text-white shadow-xs' : 'text-gray-600 hover:text-gray-900'"
          >
            <Building2 class="w-3.5 h-3.5" />
            <span>{{ $l('Payment via PIC (Vendor)', 'Budget Vendor (PIC)') }}</span>
            <span
              class="px-1.5 py-0.5 rounded-full text-[10px] font-mono"
              :class="activeSubTab === 'VENDOR' ? 'bg-white/20 text-white' : 'bg-amber-50 text-amber-800'"
            >
              {{ vendorRowsAll.length }}
            </span>
          </button>

          <button
            type="button"
            @click="activeSubTab = 'EMPLOYEE'"
            class="px-4 py-2 rounded-xl transition cursor-pointer flex items-center gap-1.5"
            :class="activeSubTab === 'EMPLOYEE' ? 'bg-emerald-600 text-white shadow-xs' : 'text-gray-600 hover:text-gray-900'"
          >
            <Users class="w-3.5 h-3.5" />
            <span>{{ $l('Budget Employee (Reimburse)', 'Budget Karyawan (Reimburse)') }}</span>
            <span
              class="px-1.5 py-0.5 rounded-full text-[10px] font-mono"
              :class="activeSubTab === 'EMPLOYEE' ? 'bg-white/20 text-white' : 'bg-emerald-50 text-emerald-700'"
            >
              {{ employeeRowsAll.length }}
            </span>
          </button>
        </div>

        <!-- Import / Export / Save Buttons -->
        <div class="flex flex-wrap items-center gap-2 shrink-0">
          <button
            type="button"
            @click="downloadBudgetTemplateXlsx"
            class="px-3 py-2 rounded-xl bg-white hover:bg-gray-50 border border-gray-300 text-gray-700 text-xs font-bold flex items-center gap-1.5 cursor-pointer"
          >
            <Download class="w-3.5 h-3.5 text-[#0067AC]" />
            <span>{{ $l('Template .xlsx', 'Templat .xlsx') }}</span>
          </button>

          <button
            type="button"
            @click="budgetImportInputRef?.click()"
            class="px-3.5 py-2 rounded-xl bg-blue-50 hover:bg-blue-100 border border-blue-200 text-[#0067AC] text-xs font-bold flex items-center gap-1.5 cursor-pointer"
          >
            <Upload class="w-3.5 h-3.5" />
            <span>{{ $l('Import Excel', 'Import Excel') }}</span>
          </button>
          <input
            ref="budgetImportInputRef"
            type="file"
            accept=".xlsx,.xls,.csv"
            class="hidden"
            @change="handleBudgetImportFileChange"
          />

          <button
            type="button"
            @click="exportCurrentMatrixXlsx"
            class="px-3 py-2 rounded-xl bg-white hover:bg-gray-50 border border-gray-300 text-gray-700 text-xs font-bold flex items-center gap-1.5 cursor-pointer"
          >
            <FileSpreadsheet class="w-3.5 h-3.5 text-emerald-700" />
            <span>{{ $l('Export .xlsx', 'Ekspor .xlsx') }}</span>
          </button>

          <button
            type="button"
            @click="fetchEmployeeBudgets"
            class="px-3 py-2 rounded-xl border border-gray-300 text-xs font-bold text-gray-600 hover:bg-gray-50 flex items-center gap-1.5 cursor-pointer"
          >
            <RefreshCw class="w-3.5 h-3.5" :class="{ 'animate-spin': loading }" />
          </button>

          <button
            type="button"
            :disabled="saving"
            @click="saveEmployeeBudgets"
            class="px-5 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold flex items-center gap-1.5 shadow-sm disabled:opacity-50 cursor-pointer"
          >
            <Save class="w-4 h-4" />
            <span>{{ saving ? $l('Saving...', 'Menyimpan...') : $l('Save All Changes', 'Simpan Perubahan') }}</span>
          </button>
        </div>
      </div>

      <!-- Filter + Add Row + Quick Fill Bar -->
      <div class="flex flex-wrap items-end justify-between gap-3 text-xs">
        <div class="flex flex-wrap items-end gap-2.5">
          <div>
            <label class="block text-[10px] font-bold uppercase text-gray-500 mb-1">{{ $l('Search Row', 'Cari Baris') }}</label>
            <input
              v-model="searchKeyword"
              type="text"
              :placeholder="$l('NIK, Name, Position, Placement...', 'NIK, Nama, Jabatan, Penempatan...')"
              class="px-3 py-2 rounded-xl bg-gray-50 border border-gray-200 font-medium text-gray-800 w-52 focus:border-[#0067AC] focus:outline-none"
            />
          </div>

          <div>
            <label class="block text-[10px] font-bold uppercase text-gray-500 mb-1">{{ $l('Filter Class ID', 'Filter Class ID') }}</label>
            <select
              v-model="selectedClassId"
              class="px-3 py-2 rounded-xl bg-gray-50 border border-gray-200 font-semibold text-gray-800 focus:border-[#0067AC] focus:outline-none"
            >
              <option value="ALL">{{ $l('All Classes', 'Semua Kelas') }} ({{ classes.length }})</option>
              <option v-for="c in classes" :key="c.id" :value="c.id">{{ c.class_code }} — {{ c.batch_name }}</option>
            </select>
          </div>

          <div class="flex flex-wrap items-end gap-2 pl-0 md:pl-3 md:border-l border-gray-200">
            <div>
              <label class="block text-[10px] font-bold uppercase text-gray-500 mb-1">{{ $l('Quick Fill Column', 'Isi Cepat Kolom') }}</label>
              <select
                v-model="quickFillKey"
                class="px-3 py-2 rounded-xl bg-gray-50 border border-gray-200 font-semibold text-gray-800 focus:border-[#0067AC] focus:outline-none max-w-[190px]"
              >
                <option v-for="col in schema" :key="col.key" :value="col.key">{{ colLabel(col) }}</option>
              </select>
            </div>
            <div class="w-36">
              <label class="block text-[10px] font-bold uppercase text-gray-500 mb-1">{{ $l('Amount', 'Nominal') }}</label>
              <AppNumberInput v-model="quickFillAmount" prefix="Rp" size="sm" align="right" placeholder="0" />
            </div>
            <button
              type="button"
              @click="applyQuickFillToVisible"
              class="px-3 py-2 rounded-xl bg-gray-100 hover:bg-[#EBF4FC] text-gray-800 hover:text-[#0067AC] font-bold transition flex items-center gap-1.5 cursor-pointer"
            >
              <Copy class="w-3.5 h-3.5" />
              <span>{{ $l('Apply', 'Terapkan') }}</span>
            </button>
          </div>
        </div>

        <button
          type="button"
          @click="addMatrixRow()"
          class="px-4 py-2 rounded-xl bg-[#0067AC] hover:bg-[#00558F] text-white text-xs font-bold flex items-center gap-1.5 shadow-2xs cursor-pointer"
        >
          <Plus class="w-3.5 h-3.5" />
          <span>{{
            activeSubTab === 'VENDOR'
              ? $l('Add Vendor / To Be Discuss Row', 'Tambah Baris Vendor / To Be Discuss')
              : activeSubTab === 'EMPLOYEE'
                ? $l('Add Employee Reimburse Row', 'Tambah Baris Reimburse Karyawan')
                : $l('Add Budget Row', 'Tambah Baris Baru')
          }}</span>
        </button>
      </div>

      <div
        v-if="unitemizedTab1BulkyGap > 0 && activeSubTab !== 'EMPLOYEE'"
        class="p-3 rounded-2xl bg-amber-50/80 border border-amber-200 text-amber-900 text-[11px] flex items-center justify-between gap-2"
      >
        <span>
          {{ $l(
            `Tab 1 RAB currently has ${formatRupiah(unitemizedTab1BulkyGap)} Company/Vendor budget without itemized rows yet. Add rows or import Excel to itemize it.`,
            `Tab 1 RAB saat ini memiliki pagu Perusahaan/Vendor sebesar ${formatRupiah(unitemizedTab1BulkyGap)} tanpa rincian baris. Tambah baris atau Import Excel untuk merincinya.`
          ) }}
        </span>
      </div>
    </div>

    <!-- UNIFIED EXCEL-FORMAT TABLE (No Item column, clean horizontal columns without overlap) -->
    <div class="bg-white rounded-3xl border border-gray-200 shadow-xs overflow-hidden">
      <div v-if="loading" class="p-12 text-center text-xs text-gray-500">
        {{ $l('Loading budget spreadsheet...', 'Memuat tabel anggaran format Excel...') }}
      </div>

      <div v-else class="overflow-x-auto">
        <table class="w-full text-left border-collapse text-xs">
          <thead>
            <tr class="bg-[#E2E8F0]/80 text-[10px] font-extrabold text-gray-700 uppercase tracking-wider border-b-2 border-gray-300">
              <th class="py-3 px-2.5 w-10 text-center border-r border-gray-200 bg-gray-100 sticky left-0 z-20">No</th>
              <th class="py-3 px-2.5 min-w-[140px] border-r border-gray-200">Class ID</th>
              <th class="py-3 px-2.5 min-w-[100px] border-r border-gray-200">Program ID</th>
              <th class="py-3 px-2.5 min-w-[145px] border-r border-gray-200">NIK</th>
              <th class="py-3 px-2.5 min-w-[200px] border-r border-gray-200">Name</th>
              <th class="py-3 px-2.5 min-w-[155px] border-r border-gray-200">Position</th>
              <th class="py-3 px-2.5 min-w-[145px] border-r border-gray-200">Placement</th>
              <th class="py-3 px-2.5 w-20 text-center border-r border-gray-200">Grade</th>
              <th class="py-3 px-2.5 min-w-[175px] border-r border-gray-200">
                {{ $l('Payment Method', 'Metode Pembayaran') }}
              </th>
              <th
                v-for="col in schema"
                :key="col.key"
                class="py-3 px-2.5 min-w-[145px] border-r border-gray-200"
              >
                <div class="flex items-center gap-1">
                  <span class="w-1.5 h-1.5 rounded-full shrink-0" :class="col.is_custom ? 'bg-emerald-500' : 'bg-[#0067AC]'"></span>
                  <span class="truncate" :title="colLabel(col)">{{ colLabel(col) }}</span>
                </div>
              </th>
              <th class="py-3 px-3 min-w-[140px] text-right bg-blue-50 text-[#002855] border-r border-gray-200">
                Total
              </th>
              <th class="py-3 px-2 w-12 text-center">{{ $l('Act', 'Hps') }}</th>
            </tr>
          </thead>

          <tbody class="divide-y divide-gray-200">
            <tr v-if="visibleRows.length === 0">
              <td :colspan="11 + schema.length" class="py-10 text-center text-gray-400 font-semibold">
                {{
                  activeSubTab === 'VENDOR'
                    ? $l('No Payment via PIC / Vendor rows yet. Add a row or switch a row to Payment via PIC.', 'Belum ada baris Payment via PIC / Vendor. Tambah baris atau pilih metode Payment via PIC.')
                    : activeSubTab === 'EMPLOYEE'
                      ? $l('No Reimburse Mandiri rows yet. Enroll participants in Class tab, add a row, or import Excel.', 'Belum ada baris Reimburse Mandiri. Daftarkan peserta di tab Class, tambah baris, atau Import Excel.')
                      : $l('No budget rows yet. Click "Add Budget Row" or "Import Excel" above.', 'Belum ada data budget. Klik "Tambah Baris Baru" atau "Import Excel" di atas.')
                }}
              </td>
            </tr>

            <tr
              v-for="(row, idx) in visibleRows"
              :key="row.uid"
              class="hover:bg-blue-50/20 transition"
              :class="row.allocation_scope === 'BULKY' && activeSubTab === 'OVERVIEW' ? 'bg-amber-50/25' : ''"
            >
              <!-- No (Sticky left-0 only) -->
              <td class="py-2 px-2.5 text-center font-mono text-gray-400 border-r border-gray-100 sticky left-0 bg-white z-10">
                {{ idx + 1 }}
              </td>

              <!-- Class ID -->
              <td class="py-2 px-2 border-r border-gray-100">
                <span v-if="row.is_enrollment" class="font-mono text-[11px] font-bold text-[#0067AC]">{{ row.class_code }}</span>
                <select
                  v-else
                  :value="row.training_class_id || ''"
                  @change="onRowClassChange(row, $event.target.value)"
                  class="w-full px-2 py-1 rounded-lg border border-gray-300 bg-white text-[11px] font-mono text-gray-800"
                >
                  <option value="">-</option>
                  <option v-for="c in classes" :key="c.id" :value="c.id">{{ c.class_code }}</option>
                </select>
              </td>

              <!-- Program ID -->
              <td class="py-2 px-2 font-mono text-[11px] text-gray-500 border-r border-gray-100">
                {{ programCode || '-' }}
              </td>

              <!-- NIK -->
              <td class="py-2 px-2 border-r border-gray-100">
                <span v-if="row.is_enrollment" class="font-mono text-[11px] text-gray-700">{{ row.nik || '-' }}</span>
                <input
                  v-else
                  v-model="row.nik"
                  type="text"
                  list="bws-budget-karyawan-niks"
                  @change="onRowNikInput(row)"
                  @blur="onRowNikInput(row)"
                  :placeholder="$l('NIK or To Be Discuss', 'NIK / To Be Discuss')"
                  class="w-full px-2 py-1 rounded-lg border border-gray-300 bg-white font-mono text-[11px] text-gray-900 focus:border-[#0067AC] focus:outline-none"
                />
              </td>

              <!-- Name (editable for non-enrollment including "To Be Discuss") -->
              <td class="py-2 px-2 border-r border-gray-100">
                <span v-if="row.is_enrollment" class="font-bold text-gray-900 block truncate max-w-[190px]" :title="row.employee_name">
                  {{ row.employee_name }}
                </span>
                <input
                  v-else
                  v-model="row.employee_name"
                  type="text"
                  :placeholder="$l('To Be Discuss / Employee Name', 'To Be Discuss / Nama')"
                  class="w-full px-2 py-1 rounded-lg border border-gray-300 bg-white font-bold text-[11px] text-gray-900 focus:border-[#0067AC] focus:outline-none"
                />
              </td>

              <!-- Position -->
              <td class="py-2 px-2 border-r border-gray-100">
                <span v-if="row.is_enrollment" class="text-[11px] text-gray-700 block truncate max-w-[150px]">{{ row.position || '-' }}</span>
                <input
                  v-else
                  v-model="row.position"
                  type="text"
                  :placeholder="$l('Position', 'Jabatan')"
                  class="w-full px-2 py-1 rounded-lg border border-gray-300 bg-white text-[11px] text-gray-800 focus:border-[#0067AC] focus:outline-none"
                />
              </td>

              <!-- Placement -->
              <td class="py-2 px-2 border-r border-gray-100">
                <span v-if="row.is_enrollment" class="text-[11px] text-gray-700 block truncate max-w-[135px]">{{ row.placement || '-' }}</span>
                <input
                  v-else
                  v-model="row.placement"
                  type="text"
                  :placeholder="$l('Placement / Branch', 'Penempatan')"
                  class="w-full px-2 py-1 rounded-lg border border-gray-300 bg-white text-[11px] text-gray-800 focus:border-[#0067AC] focus:outline-none"
                />
              </td>

              <!-- Grade -->
              <td class="py-2 px-2 text-center border-r border-gray-100">
                <span v-if="row.is_enrollment" class="font-mono text-[11px] font-bold text-gray-700">{{ row.grade || '-' }}</span>
                <input
                  v-else
                  v-model="row.grade"
                  type="text"
                  placeholder="-"
                  class="w-14 px-1.5 py-1 rounded-lg border border-gray-300 bg-white text-center font-mono text-[11px] text-gray-800 focus:border-[#0067AC] focus:outline-none"
                />
              </td>

              <!-- Payment Method / Budget Allocation (Editable on EVERY row!) -->
              <td class="py-2 px-2 border-r border-gray-100">
                <select
                  :value="row.allocation_scope"
                  @change="onRowScopeChange(row, $event.target.value)"
                  class="w-full px-2 py-1 rounded-lg border text-[11px] font-bold cursor-pointer"
                  :class="row.allocation_scope === 'EMPLOYEE' ? 'bg-emerald-50 border-emerald-300 text-emerald-800' : 'bg-amber-50 border-amber-300 text-amber-800'"
                >
                  <option value="EMPLOYEE">{{ $l('Reimburse Mandiri', 'Reimburse Mandiri') }}</option>
                  <option value="BULKY">{{ $l('Payment via PIC (Vendor)', 'Payment via PIC (Vendor)') }}</option>
                </select>
              </td>

              <!-- Budget Component Amounts -->
              <td
                v-for="col in schema"
                :key="col.key"
                class="py-1.5 px-1.5 border-r border-gray-100"
              >
                <AppNumberInput
                  v-model="row.budgets[col.key]"
                  @update:model-value="onBudgetCellChanged"
                  prefix="Rp"
                  size="sm"
                  align="right"
                  placeholder="0"
                />
              </td>

              <!-- Row Total -->
              <td class="py-2 px-3 text-right font-mono font-extrabold text-[#002855] bg-blue-50/30 border-r border-gray-100 whitespace-nowrap">
                {{ formatRupiah(getRowTotal(row)) }}
              </td>

              <!-- Delete / Clear Action -->
              <td class="py-2 px-2 text-center">
                <button
                  type="button"
                  @click="removeMatrixRow(row)"
                  class="p-1 text-gray-400 hover:text-rose-600 rounded-lg transition cursor-pointer"
                  :title="row.is_enrollment ? $l('Reset row amounts to 0', 'Kosongkan nominal baris') : $l('Remove row', 'Hapus baris')"
                >
                  <Trash2 class="w-3.5 h-3.5" />
                </button>
              </td>
            </tr>
          </tbody>

          <!-- Excel-style Column Totals Footer -->
          <tfoot v-if="visibleRows.length > 0" class="bg-[#F1F5F9] border-t-2 border-gray-300 font-extrabold text-xs">
            <tr>
              <td
                colspan="9"
                class="py-3 px-4 text-right text-gray-800 uppercase tracking-wider border-r border-gray-200"
              >
                {{ $l('TOTAL', 'TOTAL') }} ({{ visibleRows.length }} {{ $l('Rows', 'Baris') }})
              </td>
              <td
                v-for="col in schema"
                :key="col.key"
                class="py-3 px-2.5 text-right font-mono text-gray-900 border-r border-gray-200 whitespace-nowrap"
              >
                {{ formatRupiah(getVisibleColumnSum(col.key)) }}
              </td>
              <td class="py-3 px-3 text-right font-mono text-sm text-[#0067AC] bg-blue-100/60 border-r border-gray-200 whitespace-nowrap">
                {{ formatRupiah(visibleGrandTotal) }}
              </td>
              <td></td>
            </tr>
          </tfoot>
        </table>
      </div>

      <datalist id="bws-budget-karyawan-niks">
        <option v-for="k in karyawans" :key="k.karyawan_id" :value="k.nik">
          {{ k.nik }} — {{ k.nama }} ({{ k.jabatan }} • {{ k.kantor_cabang }})
        </option>
      </datalist>
    </div>

    <!-- Modal Preview Import Excel Budget -->
    <div
      v-if="showBudgetImportModal"
      class="fixed inset-0 z-50 bg-slate-900/50 backdrop-blur-xs flex items-center justify-center p-4"
    >
      <div class="bg-white rounded-3xl w-full max-w-6xl max-h-[92vh] flex flex-col shadow-2xl border border-gray-200 overflow-hidden">
        <div class="px-6 py-4 bg-[#F8FAFC] border-b border-gray-200 flex items-center justify-between gap-3">
          <div class="flex items-center gap-3 min-w-0">
            <div class="w-10 h-10 rounded-2xl bg-[#EBF4FC] text-[#0067AC] flex items-center justify-center shrink-0 border border-blue-200">
              <FileSpreadsheet class="w-5 h-5" />
            </div>
            <div class="min-w-0">
              <h4 class="text-sm font-extrabold text-gray-900">
                {{ $l('Preview Import Excel Budget', 'Pratinjau Import Excel Budget') }}
              </h4>
              <p class="text-[11px] text-gray-500 font-mono truncate">
                {{ budgetImportFileName }} • Program {{ programCode }}
              </p>
            </div>
          </div>
          <button type="button" @click="showBudgetImportModal = false" class="p-1.5 text-gray-400 hover:text-gray-700 cursor-pointer">
            <X class="w-5 h-5" />
          </button>
        </div>

        <div class="p-6 overflow-y-auto space-y-5 flex-1">
          <div class="grid grid-cols-1 md:grid-cols-3 gap-3 p-4 rounded-2xl bg-[#F8FAFC] border border-gray-200 text-xs">
            <div>
              <label class="block text-[10px] font-bold uppercase text-gray-500 mb-1">
                {{ $l('Import Strategy', 'Mode Import Budget') }}
              </label>
              <select
                v-model="budgetImportStrategy"
                @change="runBudgetPreviewRequest"
                class="w-full px-3 py-2 rounded-xl bg-white border border-gray-300 font-semibold text-gray-800"
              >
                <option value="replace">{{ $l('Replace Existing Budget Matrix (Recommended)', 'Ganti Semua Budget Tab Ini (Disarankan)') }}</option>
                <option value="merge">{{ $l('Merge / Update Matching Rows', 'Gabung / Perbarui Baris yg Cocok') }}</option>
              </select>
            </div>

            <div>
              <label class="block text-[10px] font-bold uppercase text-gray-500 mb-1">
                {{ $l('Combined Column "Meals/Meeting Package"', 'Pemetaan Kolom "Meals/Meeting Package"') }}
              </label>
              <select
                v-model="budgetMealsPackageTarget"
                @change="runBudgetPreviewRequest"
                class="w-full px-3 py-2 rounded-xl bg-white border border-gray-300 font-semibold text-gray-800"
              >
                <option value="budget_meals">{{ $l('Map to Meals & Refreshments', 'Masukkan ke Konsumsi & Hidangan (Meals)') }}</option>
                <option value="budget_meeting_package">{{ $l('Map to Meeting Package', 'Masukkan ke Paket Ruang Pertemuan') }}</option>
              </select>
            </div>

            <div class="flex items-end pb-1.5">
              <label class="inline-flex items-center gap-2 cursor-pointer font-semibold text-gray-800">
                <input
                  v-model="budgetAutoEnrollMissing"
                  type="checkbox"
                  @change="runBudgetPreviewRequest"
                  class="rounded border-gray-300 text-[#0067AC]"
                />
                <span>{{ $l('Auto-enroll valid Master Karyawan not yet in Class', 'Otomatis daftarkan karyawan valid yg belum di kelas') }}</span>
              </label>
            </div>
          </div>

          <div v-if="budgetImportLoading" class="py-10 text-center space-y-3">
            <div class="w-8 h-8 border-4 border-[#0067AC] border-t-transparent rounded-full animate-spin mx-auto"></div>
            <p class="text-xs text-gray-500 font-semibold">
              {{ $l('Validating NIK against Master Karyawan & routing Payment Method...', 'Memvalidasi NIK terhadap Master Karyawan & rute Metode Pembayaran...') }}
            </p>
          </div>

          <div v-else-if="budgetImportError" class="p-4 rounded-2xl bg-rose-50 border border-rose-200 text-rose-800 text-xs font-semibold flex items-center gap-2">
            <AlertCircle class="w-4 h-4 shrink-0" />
            <span>{{ budgetImportError }}</span>
          </div>

          <template v-else-if="budgetImportPreview">
            <div class="grid grid-cols-2 lg:grid-cols-5 gap-3">
              <div class="p-3.5 rounded-2xl bg-slate-50 border border-gray-200">
                <span class="text-[10px] font-bold uppercase text-gray-500 block">{{ $l('Valid / Total Rows', 'Baris Valid / Total') }}</span>
                <span class="text-lg font-extrabold font-mono text-gray-900">
                  {{ budgetImportPreview.summary?.valid_rows || 0 }} / {{ budgetImportPreview.summary?.total_rows || 0 }}
                </span>
              </div>
              <div class="p-3.5 rounded-2xl bg-rose-50 border border-rose-200">
                <span class="text-[10px] font-bold uppercase text-rose-700 block">{{ $l('Rejected Rows', 'Ditolak') }}</span>
                <span class="text-lg font-extrabold font-mono text-rose-700">{{ budgetImportPreview.summary?.rejected_rows || 0 }}</span>
              </div>
              <div class="p-3.5 rounded-2xl bg-emerald-50 border border-emerald-200">
                <span class="text-[10px] font-bold uppercase text-emerald-700 block">{{ $l('Reimburse Mandiri', 'Reimburse Mandiri') }}</span>
                <span class="text-base font-extrabold font-mono text-emerald-700">{{ formatRupiah(budgetImportPreview.summary?.employee_total) }}</span>
              </div>
              <div class="p-3.5 rounded-2xl bg-amber-50 border border-amber-200">
                <span class="text-[10px] font-bold uppercase text-amber-800 block">{{ $l('Payment via PIC', 'Payment via PIC') }}</span>
                <span class="text-base font-extrabold font-mono text-amber-800">{{ formatRupiah(budgetImportPreview.summary?.bulky_total) }}</span>
              </div>
              <div class="p-3.5 rounded-2xl bg-[#EBF4FC] border border-blue-200">
                <span class="text-[10px] font-bold uppercase text-[#0067AC] block">{{ $l('Grand Total RAB', 'Total RAB Import') }}</span>
                <span class="text-base font-extrabold font-mono text-[#002855]">{{ formatRupiah(budgetImportPreview.summary?.grand_total) }}</span>
              </div>
            </div>

            <div
              v-if="(budgetImportPreview.summary?.rejected_rows || 0) > 0"
              class="p-3.5 rounded-2xl bg-amber-50 border border-amber-200 text-amber-900 text-xs flex items-center gap-2"
            >
              <AlertTriangle class="w-4 h-4 text-amber-600 shrink-0" />
              <span>
                {{ $l(
                  `${budgetImportPreview.summary.rejected_rows} row(s) are rejected (employee NIK not found in Master Karyawan / class mismatch / zero amount) and will be skipped.`,
                  `${budgetImportPreview.summary.rejected_rows} baris ditolak (NIK pegawai tidak ada di Master Karyawan / kelas tidak cocok / nominal 0) dan akan dilewati saat disimpan.`
                ) }}
              </span>
            </div>

            <div class="flex flex-wrap items-center justify-between gap-2">
              <div class="flex items-center gap-1.5 text-[11px] font-bold">
                <button
                  type="button"
                  @click="budgetImportFilter = 'ALL'"
                  class="px-3 py-1 rounded-lg cursor-pointer"
                  :class="budgetImportFilter === 'ALL' ? 'bg-[#0067AC] text-white' : 'bg-gray-100 text-gray-600'"
                >
                  {{ $l('All', 'Semua') }} ({{ budgetImportPreview.summary?.total_rows || 0 }})
                </button>
                <button
                  type="button"
                  @click="budgetImportFilter = 'EMPLOYEE'"
                  class="px-3 py-1 rounded-lg cursor-pointer"
                  :class="budgetImportFilter === 'EMPLOYEE' ? 'bg-emerald-600 text-white' : 'bg-gray-100 text-gray-600'"
                >
                  Reimburse Mandiri ({{ (budgetImportPreview.summary?.participant_count || 0) + (budgetImportPreview.summary?.internal_facilitator_count || 0) }})
                </button>
                <button
                  type="button"
                  @click="budgetImportFilter = 'BULKY'"
                  class="px-3 py-1 rounded-lg cursor-pointer"
                  :class="budgetImportFilter === 'BULKY' ? 'bg-amber-600 text-white' : 'bg-gray-100 text-gray-600'"
                >
                  Payment via PIC ({{ (budgetImportPreview.summary?.external_facilitator_count || 0) + (budgetImportPreview.summary?.pic_vendor_count || 0) }})
                </button>
                <button
                  type="button"
                  @click="budgetImportFilter = 'REJECTED'"
                  class="px-3 py-1 rounded-lg cursor-pointer"
                  :class="budgetImportFilter === 'REJECTED' ? 'bg-rose-600 text-white' : 'bg-gray-100 text-gray-600'"
                >
                  {{ $l('Rejected', 'Ditolak') }} ({{ budgetImportPreview.summary?.rejected_rows || 0 }})
                </button>
              </div>
              <span class="text-[11px] text-gray-500">
                {{ $l('Change Payment Method per row below if needed.', 'Ubah Metode Pembayaran per baris di bawah bila perlu.') }}
              </span>
            </div>

            <div class="overflow-x-auto rounded-2xl border border-gray-200">
              <table class="w-full text-left border-collapse text-xs">
                <thead>
                  <tr class="bg-gray-50 text-[10px] font-extrabold uppercase tracking-wider text-gray-600 border-b border-gray-200">
                    <th class="py-2.5 px-3 w-10 text-center">{{ $l('Row', 'Br') }}</th>
                    <th class="py-2.5 px-3">{{ $l('Class', 'Kelas') }}</th>
                    <th class="py-2.5 px-3">NIK &amp; {{ $l('Name', 'Nama') }}</th>
                    <th class="py-2.5 px-3">{{ $l('Position / Placement / Grade', 'Jabatan / Penempatan / Grade') }}</th>
                    <th class="py-2.5 px-3 w-44">{{ $l('Payment Method', 'Metode Pembayaran') }}</th>
                    <th class="py-2.5 px-3">{{ $l('Components & Total', 'Komponen & Total') }}</th>
                    <th class="py-2.5 px-3">{{ $l('Status', 'Status') }}</th>
                  </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                  <tr
                    v-for="r in filteredBudgetPreviewRows"
                    :key="r.row_key"
                    :class="r.status === 'REJECTED' ? 'bg-rose-50/40' : 'hover:bg-gray-50/60'"
                  >
                    <td class="py-2 px-3 text-center font-mono text-gray-400">{{ r.row_no }}</td>
                    <td class="py-2 px-3 font-mono text-[11px] text-gray-700">{{ r.class_code }}</td>
                    <td class="py-2 px-3">
                      <div class="flex items-center gap-1.5 flex-wrap">
                        <span class="font-bold text-gray-900">{{ r.name }}</span>
                        <span
                          v-if="r.master_matched"
                          class="px-1.5 py-0.5 rounded bg-emerald-50 text-emerald-700 border border-emerald-200 text-[9px] font-bold"
                        >
                          Master ✓
                        </span>
                      </div>
                      <p class="text-[10px] font-mono text-gray-500">{{ r.nik }}</p>
                    </td>
                    <td class="py-2 px-3 text-[11px] text-gray-600">
                      <p>{{ r.position }}</p>
                      <p class="text-[10px] text-gray-400">{{ r.placement }} • Gr. {{ r.grade }}</p>
                    </td>
                    <td class="py-2 px-3">
                      <select
                        :value="r.allocation_scope"
                        @change="onRowScopeOverrideChange(r.row_key, $event.target.value)"
                        class="w-full px-2 py-1 rounded-lg border text-[11px] font-bold"
                        :class="r.allocation_scope === 'EMPLOYEE' ? 'bg-emerald-50 border-emerald-300 text-emerald-800' : 'bg-amber-50 border-amber-300 text-amber-800'"
                      >
                        <option value="EMPLOYEE">Reimburse Mandiri</option>
                        <option value="BULKY">Payment via PIC (Vendor)</option>
                      </select>
                    </td>
                    <td class="py-2 px-3">
                      <p class="font-mono font-extrabold text-gray-900">{{ formatRupiah(r.total_amount) }}</p>
                      <div class="flex flex-wrap gap-1 mt-0.5">
                        <span
                          v-for="(tag, tIdx) in formatBreakdownTags(r.amounts)"
                          :key="tIdx"
                          class="px-1.5 py-0.5 rounded bg-gray-100 text-gray-600 font-mono text-[9px]"
                        >
                          {{ tag }}
                        </span>
                      </div>
                    </td>
                    <td class="py-2 px-3 text-[11px]">
                      <span
                        class="px-2 py-0.5 rounded-full text-[10px] font-extrabold border inline-block mb-0.5"
                        :class="r.status === 'REJECTED' ? 'bg-rose-100 text-rose-800 border-rose-200' : 'bg-emerald-50 text-emerald-700 border-emerald-200'"
                      >
                        {{ r.status === 'REJECTED' ? $l('REJECTED', 'DITOLAK') : 'VALID' }}
                      </span>
                      <p :class="r.status === 'REJECTED' ? 'text-rose-700 font-semibold' : 'text-gray-500'">{{ r.reason }}</p>
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>
          </template>
        </div>

        <div class="px-6 py-4 bg-gray-50 border-t border-gray-200 flex flex-wrap items-center justify-between gap-3">
          <span class="text-[11px] text-gray-500">
            {{ $l('Valid rows immediately populate Overview, Payment via PIC, Budget Employee, and Program RAB.', 'Baris VALID langsung mengisi tab Overview, Budget Vendor (PIC), Budget Karyawan, dan RAB Program.') }}
          </span>
          <div class="flex items-center gap-2">
            <button
              type="button"
              @click="showBudgetImportModal = false"
              class="px-4 py-2 rounded-xl border border-gray-300 bg-white text-gray-700 text-xs font-bold hover:bg-gray-100 cursor-pointer"
            >
              {{ $l('Cancel', 'Batal') }}
            </button>
            <button
              v-if="budgetImportPreview"
              type="button"
              :disabled="budgetImportCommitting || (budgetImportPreview.summary?.valid_rows || 0) === 0"
              @click="commitBudgetImport"
              class="px-5 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold flex items-center gap-1.5 shadow-sm disabled:opacity-50 cursor-pointer"
            >
              <CheckCircle2 class="w-4 h-4" />
              <span>{{ budgetImportCommitting ? $l('Importing...', 'Mengimport...') : $l('Confirm & Apply Budget Import', 'Konfirmasi & Terapkan Import Budget') }}</span>
            </button>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>
