<script setup>
import { ref, computed, onMounted } from 'vue'
import {
  ArrowLeft,
  Plus,
  Trash2,
  Calendar,
  Wallet,
  Save,
  AlertCircle,
  CheckCircle2,
  ChevronRight,
  FileUp,
  Paperclip,
  X,
  FileText,
  Layers,
  RotateCcw,
  ShieldCheck,
  Building2,
  ChevronDown,
  FileSpreadsheet,
  Download,
  Upload
} from 'lucide-vue-next'
import apiClient from '@/api/client'
import { useAuthStore } from '@/stores/auth'
import { useI18n } from '@/i18n'
import { useConfirm } from '@/composables/useConfirm'
import TnaApprovalWorkflowPanel from './TnaApprovalWorkflowPanel.vue'

const { l, t } = useI18n()
const { confirmAction } = useConfirm()

const props = defineProps({
  editProposalId: {
    type: [Number, String],
    default: null
  }
})

const emit = defineEmits(['back', 'created', 'refresh-list'])
const auth = useAuthStore()

const isEditMode = computed(() => !!props.editProposalId)
const editingProposal = ref(null)
const flowSteps = ref([])
const currentStep = ref(null)
const canApprove = ref(false)
const existingAttachment = ref(null)

// Master Data State
const loadingMasters = ref(true)
const mainCategories = ref([])
const categories = ref([])
const fiscalYears = ref([])

function resolveCategoryMainName(cat) {
  if (!cat) return ''
  if (cat.main_category) return cat.main_category
  if (cat.main_category_ref?.name) return cat.main_category_ref.name
  if (cat.main_category_id) {
    const matchedMain = mainCategories.value.find(m => Number(m.id) === Number(cat.main_category_id))
    if (matchedMain) return matchedMain.name
  }
  return ''
}

const selectedFiscalYear = computed(() => {
  return fiscalYears.value.find(y => Number(y.year) === Number(form.value.year))
})

const isYearAlreadyRegistered = computed(() => {
  if (isEditMode.value) return false
  return (selectedFiscalYear.value?.tna_proposals_count || 0) > 0
})

// Form State matching Excel wireframe
const form = ref({
  year: 2026,
  tna_status: 'Aktif',
  minimum_regulator_investment: 0,
  investment_projection: 0,
  strategic_objective: '',
  department: 'Human Capital & Corporate Academy (Bank-Wide Plan)',
  items: []
})

// File Attachment State
const selectedFile = ref(null)
const fileInputRef = ref(null)

const isSubmitting = ref(false)
const feedback = ref({ type: '', message: '' })

function formatRupiah(num) {
  if (num === null || num === undefined) return 'Rp 0'
  return new Intl.NumberFormat('id-ID', {
    style: 'currency',
    currency: 'IDR',
    maximumFractionDigits: 0
  }).format(num)
}

function formatFileSize(bytes) {
  if (!bytes) return '0 B'
  const k = 1024
  const sizes = ['B', 'KB', 'MB', 'GB']
  const i = Math.floor(Math.log(bytes) / Math.log(k))
  return parseFloat((bytes / Math.pow(k, i)).toFixed(1)) + ' ' + sizes[i]
}

// Total Calculation
const totalInvestment = computed(() => {
  return form.value.items.reduce((sum, item) => sum + (Number(item.budget) || 0), 0)
})

// Import Excel State & Methods
const showImportModal = ref(false)
const importFile = ref(null)
const importFileInputRef = ref(null)
const isParsingExcel = ref(false)
const importError = ref('')
const parsedItems = ref([])
const importMode = ref('replace') // 'replace' | 'append'

const parsedItemsTotal = computed(() => {
  return parsedItems.value.reduce((sum, item) => sum + (Number(item.budget) || 0), 0)
})

const unmatchedCategoryCount = computed(() => {
  return parsedItems.value.filter(item => item.category_unmatched).length
})

const duplicateAppendCount = computed(() => {
  if (importMode.value !== 'append') return 0
  const existingTitles = new Set(
    form.value.items.map(i => String(i.recommended_program || '').trim().toLowerCase()).filter(Boolean)
  )
  return parsedItems.value.filter(p =>
    existingTitles.has(String(p.recommended_program || '').trim().toLowerCase())
  ).length
})

function openImportModal() {
  importFile.value = null
  importError.value = ''
  parsedItems.value = []
  importMode.value = 'replace'
  if (importFileInputRef.value) importFileInputRef.value.value = ''
  showImportModal.value = true
}

function parseSpreadsheetAmount(raw) {
  if (typeof raw === 'number') {
    return Number.isFinite(raw) ? raw : 0
  }
  const str = String(raw ?? '').trim()
  if (!str) return 0
  // Strip currency symbols/spaces, keep digits, dots, commas, minus
  const cleaned = str.replace(/[^0-9.,-]/g, '')
  // If multiple dots (e.g. 65.000.000) or dot followed by 3 digits at end (65.000), treat dot as thousand separator
  if (/^\-?\d{1,3}(\.\d{3})+(,\d+)?$/.test(cleaned)) {
    return Number(cleaned.replace(/\./g, '').replace(',', '.')) || 0
  }
  // If comma thousand separators (e.g. 65,000,000 or 65,000,000.00)
  if (/^\-?\d{1,3}(,\d{3})+(\.\d+)?$/.test(cleaned)) {
    return Number(cleaned.replace(/,/g, '')) || 0
  }
  // Single comma decimal (e.g. 65000000,50)
  if (/^\-?\d+,\d{1,2}$/.test(cleaned)) {
    return Number(cleaned.replace(',', '.')) || 0
  }
  return Number(cleaned.replace(/,/g, '')) || 0
}

async function downloadTemplate() {
  const XLSX = await import('xlsx')
  const wsData = [
    [
      l('No', 'No'),
      l('Main Category', 'Main Category'),
      l('Training Category', 'Kategori Pelatihan'),
      l('Training Program Title', 'Judul Program Pelatihan'),
      l('Investment Ceiling (IDR)', 'Pagu Investasi (Rp)'),
      l('Estimated Realization (IDR)', 'Estimasi Realisasi (Rp)')
    ],
    [1, 'Operasional', 'Operasional & Layanan Perbankan', 'Frontliner, Teller & Service Excellence', 65000000, 0],
    [2, 'Operasional', 'Operasional & Layanan Perbankan', 'Back Office, Kliring & Sistem Pembayaran (SKNBI/FAST)', 55000000, 0],
    [3, 'Operasional', 'Operasional & Layanan Perbankan', 'Trade Finance & Transaksi Ekspor-Impor', 65000000, 0],
    [4, 'Kredit', 'Kredit & Pembiayaan Komersial', 'Analisis Kelayakan Kredit & Cashflow Modelling', 95000000, 0],
    [5, 'Kredit', 'Kredit & Pembiayaan Komersial', 'Mitigasi Risiko Kredit & Pencegahan NPL', 70000000, 0],
    [6, 'Risiko & Kepatuhan', 'Manajemen Risiko, Kepatuhan & Regulasi OJK', 'Sertifikasi Manajemen Risiko Perbankan (BSMR 1 - 4)', 115000000, 0],
    [7, 'Risiko & Kepatuhan', 'Manajemen Risiko, Kepatuhan & Regulasi OJK', 'APU-PPT (Anti Pencucian Uang & Pencegahan Terorisme)', 60000000, 0],
    [8, 'IT', 'Teknologi Informasi & Keamanan Siber', 'Keamanan Siber Perbankan & Kepatuhan POJK 29/2022', 110000000, 0],
    [9, 'IT', 'Teknologi Informasi & Keamanan Siber', 'Digital Banking, API Open Banking & SNAP BI', 85000000, 0],
    [10, 'Kepemimpinan', 'Kepemimpinan, Manajerial & Budaya Kerja', 'Officer Development Program (ODP) Corporate Academy', 110000000, 0],
    [11, 'Kepemimpinan', 'Kepemimpinan, Manajerial & Budaya Kerja', 'Branch Manager Leadership & P&L Business Mastery', 75000000, 0]
  ]

  const ws = XLSX.utils.aoa_to_sheet(wsData)
  ws['!cols'] = [
    { wch: 6 },
    { wch: 22 },
    { wch: 45 },
    { wch: 55 },
    { wch: 24 },
    { wch: 26 }
  ]

  const wb = XLSX.utils.book_new()
  XLSX.utils.book_append_sheet(wb, ws, l('TNA Program Breakdown', 'Rincian Program TNA'))

  XLSX.writeFile(wb, l('BWS_TNA_Program_Proposal_Template.xlsx', 'Template_Usulan_Program_TNA_BWS.xlsx'))
}

async function downloadCsvTemplate() {
  const XLSX = await import('xlsx')
  const wsData = [
    [
      l('No', 'No'),
      l('Main Category', 'Main Category'),
      l('Training Category', 'Kategori Pelatihan'),
      l('Training Program Title', 'Judul Program Pelatihan'),
      l('Investment Ceiling (IDR)', 'Pagu Investasi (Rp)'),
      l('Estimated Realization (IDR)', 'Estimasi Realisasi (Rp)')
    ],
    [1, 'Operasional', 'Operasional & Layanan Perbankan', 'Frontliner, Teller & Service Excellence', 65000000, 0],
    [2, 'Kredit', 'Kredit & Pembiayaan Komersial', 'Analisis Kelayakan Kredit & Cashflow Modelling', 95000000, 0],
    [3, 'Risiko & Kepatuhan', 'Manajemen Risiko, Kepatuhan & Regulasi OJK', 'Sertifikasi Manajemen Risiko Perbankan (BSMR 1 - 4)', 115000000, 0]
  ]
  const ws = XLSX.utils.aoa_to_sheet(wsData)
  const csvContent = XLSX.utils.sheet_to_csv(ws)
  const blob = new Blob(['\uFEFF' + csvContent], { type: 'text/csv;charset=utf-8;' })
  const url = URL.createObjectURL(blob)
  const link = document.createElement('a')
  link.href = url
  link.download = l('BWS_TNA_Program_Proposal_Template.csv', 'Template_Usulan_Program_TNA_BWS.csv')
  document.body.appendChild(link)
  link.click()
  document.body.removeChild(link)
  URL.revokeObjectURL(url)
}

function handleImportFileChange(e) {
  const file = e.target?.files?.[0]
  if (file) processExcelFile(file)
  if (e.target) e.target.value = ''
}

function handleFileDrop(e) {
  const file = e.dataTransfer?.files?.[0]
  if (file) processExcelFile(file)
}

async function processExcelFile(file) {
  importFile.value = file
  importError.value = ''
  parsedItems.value = []
  isParsingExcel.value = true

  try {
    const XLSX = await import('xlsx')
    const data = await file.arrayBuffer()
    const wb = XLSX.read(data, { type: 'array' })

    // Look for target sheet
    let targetSheet = wb.SheetNames[0]
    for (const name of wb.SheetNames) {
      const lower = name.toLowerCase()
      if (name === 'Rincian Program TNA' || lower.includes('tna') || lower.includes('program') || lower.includes('usulan')) {
        targetSheet = name
        break
      }
    }

    const sheet = wb.Sheets[targetSheet]
    if (!sheet) throw new Error(l('Data sheet not found in Excel file.', 'Sheet data tidak ditemukan di berkas Excel.'))

    const rows = XLSX.utils.sheet_to_json(sheet, { header: 1 })
    if (!rows || rows.length === 0) throw new Error(l('Excel file contains no data rows.', 'Berkas Excel tidak memiliki baris data.'))

    // Find header row
    let headerIdx = -1
    let colMainCat = -1, colCat = -1, colProg = -1, colBudget = -1, colReal = -1

    for (let r = 0; r < Math.min(rows.length, 40); r++) {
      const row = rows[r] || []
      for (let c = 0; c < row.length; c++) {
        const val = String(row[c] || '').toLowerCase().trim()
        if (val.includes('main category') || val.includes('main_category') || val.includes('kategori utama')) {
          colMainCat = c
        } else if (val.includes('kategori') || val.includes('category')) {
          colCat = c
        }
        if (val.includes('program') || val.includes('training') || val.includes('judul')) colProg = c
        if (val.includes('pagu') || val.includes('investasi') || val.includes('investment') || val.includes('budget') || val.includes('biaya')) colBudget = c
        if (val.includes('realis') || val.includes('realiz')) colReal = c
      }
      if (colProg !== -1 && colBudget !== -1) {
        headerIdx = r
        break
      }
    }

    // Fallback if no explicit header found: detect 5-col vs 6-col layout
    if (headerIdx === -1) {
      headerIdx = 0
      const firstRowLen = (rows[0] || []).length
      if (firstRowLen >= 6) {
        colMainCat = 1
        colCat = 2
        colProg = 3
        colBudget = 4
        colReal = 5
      } else {
        colCat = 1
        colProg = 2
        colBudget = 3
        colReal = 4
      }
    }

    const items = []
    const catPool = activeCategories.value.length > 0 ? activeCategories.value : categories.value
    let currentCategory = catPool[0]?.name || 'Operasional & Layanan Perbankan'
    let currentMainCategory = resolveCategoryMainName(catPool[0])

    for (let r = headerIdx + 1; r < rows.length; r++) {
      const row = rows[r] || []
      if (!row || row.length === 0) continue

      const progVal = colProg !== -1 ? String(row[colProg] || '').trim() : ''
      if (!progVal || progVal.toLowerCase() === 'total' || progVal.toLowerCase().startsWith('subtotal')) continue

      const mainCatVal = colMainCat !== -1 ? String(row[colMainCat] || '').trim() : ''
      if (mainCatVal && mainCatVal.toLowerCase() !== 'total' && !mainCatVal.toLowerCase().startsWith('subtotal')) {
        currentMainCategory = mainCatVal
      }

      const catVal = colCat !== -1 ? String(row[colCat] || '').trim() : ''
      if (catVal && catVal.toLowerCase() !== 'total' && !catVal.toLowerCase().startsWith('subtotal')) {
        currentCategory = catVal
      }

      // Match category from active master categories
      const matchedCat = catPool.find(c =>
        c.name.toLowerCase() === currentCategory.toLowerCase() ||
        c.name.toLowerCase().includes(currentCategory.toLowerCase()) ||
        currentCategory.toLowerCase().includes(c.name.toLowerCase())
      )

      const rawBudget = colBudget !== -1 ? row[colBudget] : 0
      const numBudget = parseSpreadsheetAmount(rawBudget)

      const rawReal = colReal !== -1 ? row[colReal] : 0
      const numReal = parseSpreadsheetAmount(rawReal)

      items.push({
        main_category: resolveCategoryMainName(matchedCat) || currentMainCategory,
        category_id: matchedCat?.id || null,
        category_name: matchedCat?.name || currentCategory,
        category_unmatched: !matchedCat,
        recommended_program: progVal,
        budget: numBudget,
        realization_amount: numReal
      })
    }

    if (items.length === 0) {
      throw new Error(l(
        'No readable program rows found. Ensure "Category", "Training Program", and "Investment Ceiling" columns are populated.',
        'Tidak ada baris program yang dapat dibaca. Pastikan kolom "Kategori", "Judul Program Pelatihan", dan "Pagu Investasi" terisi.'
      ))
    }

    parsedItems.value = items
  } catch (err) {
    importError.value = err.message || l('Failed to process Excel file.', 'Gagal memproses berkas Excel.')
    parsedItems.value = []
  } finally {
    isParsingExcel.value = false
  }
}

function applyImportedItems() {
  if (parsedItems.value.length === 0) return

  let appliedCount = 0
  let skippedDuplicates = 0

  if (importMode.value === 'replace') {
    form.value.items = parsedItems.value.map(({ category_unmatched, ...rest }) => rest)
    appliedCount = form.value.items.length
  } else {
    const existingTitles = new Set(
      form.value.items.map(i => String(i.recommended_program || '').trim().toLowerCase()).filter(Boolean)
    )
    const toAppend = []
    parsedItems.value.forEach(({ category_unmatched, ...rest }) => {
      const key = String(rest.recommended_program || '').trim().toLowerCase()
      if (key && existingTitles.has(key)) {
        skippedDuplicates++
        return
      }
      if (key) existingTitles.add(key)
      toAppend.push(rest)
    })
    form.value.items = [...form.value.items, ...toAppend]
    appliedCount = toAppend.length
  }

  const skippedSuffix = skippedDuplicates > 0
    ? l(
        ` (${skippedDuplicates} duplicate title(s) skipped.)`,
        ` (${skippedDuplicates} judul duplikat dilewati.)`
      )
    : ''

  feedback.value = {
    type: unmatchedCategoryCount.value > 0 ? 'warning' : 'success',
    message: l(
      `Successfully imported ${appliedCount} training programs into the TNA table.${skippedSuffix}`,
      `Berhasil mengimpor ${appliedCount} program pelatihan ke tabel TNA.${skippedSuffix}`
    )
  }

  showImportModal.value = false
}

function onFileSelect(e) {
  const file = e.target.files[0]
  if (!file) return

  const allowedTypes = [
    'application/pdf',
    'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    'application/msword',
    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    'application/vnd.ms-excel'
  ]

  if (!allowedTypes.includes(file.type) && !file.name.match(/\.(pdf|docx|doc|xlsx|xls)$/i)) {
    feedback.value = {
      type: 'error',
      message: l('Unsupported file format. Please upload a PDF, Word, or Excel document.', 'Format berkas tidak didukung. Harap unggah dokumen PDF, Word, atau Excel.')
    }
    return
  }

  if (file.size > 15 * 1024 * 1024) {
    feedback.value = {
      type: 'error',
      message: l('File size exceeds the maximum 15 MB limit.', 'Ukuran berkas melebihi batas maksimal 15 MB.')
    }
    return
  }

  selectedFile.value = file
  feedback.value = { type: '', message: '' }
}

function removeFile() {
  selectedFile.value = null
  if (fileInputRef.value) fileInputRef.value.value = ''
}

const itemColumns = computed(() => [
  { key: 'main_category', label: l('Main Category', 'Main Category'), width: '18%' },
  { key: 'category_name', label: l('Category', 'Kategori'), width: '24%' },
  { key: 'recommended_program', label: l('Training Program', 'Program Pelatihan') },
  { key: 'budget', label: l('Investment (Projection)', 'Proyeksi Investasi'), align: 'right', width: '210px' },
  { key: 'action', label: l('Action', 'Aksi'), align: 'center', width: '60px' }
])

const activeCategories = computed(() => {
  return categories.value.filter(c => {
    const isSelfActive = c.is_active !== false
    const isMainActive = !c.main_category_id || c.main_category_ref?.is_active !== false
    return isSelfActive && isMainActive
  })
})

function addItemRow() {
  const firstCat = activeCategories.value[0]
  if (!firstCat) {
    feedback.value = {
      type: 'error',
      message: l('No active categories available in Category Master. Please activate at least one category first.', 'Tidak ada kategori aktif di Master Kategori. Harap aktifkan minimal satu kategori terlebih dahulu.')
    }
    return
  }
  form.value.items.push({
    main_category: resolveCategoryMainName(firstCat),
    category_id: firstCat.id || null,
    category_name: firstCat.name,
    recommended_program: '',
    budget: 0,
    realization_amount: 0
  })
}

function getCategoryOptionsForRow(item) {
  const filtered = item?.main_category
    ? activeCategories.value.filter(c => resolveCategoryMainName(c).toLowerCase() === item.main_category.toLowerCase())
    : activeCategories.value
  const source = filtered.length > 0 ? filtered : activeCategories.value
  return source.map(c => ({
    value: c.name,
    label: c.name,
    subLabel: [
      resolveCategoryMainName(c) ? `${l('Main:', 'Induk:')} ${resolveCategoryMainName(c)}` : null,
      c.code ? l(`Code: ${c.code}`, `Kode: ${c.code}`) : null
    ].filter(Boolean).join(' • ')
  }))
}

function onMainCategoryChange(item) {
  if (!item.main_category) {
    return
  }
  const matchingCats = activeCategories.value.filter(
    c => resolveCategoryMainName(c).toLowerCase() === item.main_category.toLowerCase()
  )
  const currentStillMatches = matchingCats.some(c => c.name === item.category_name)
  if (!currentStillMatches) {
    const firstMatch = matchingCats[0]
    item.category_id = firstMatch ? firstMatch.id : null
    item.category_name = firstMatch ? firstMatch.name : ''
  }
}

function onCategoryChange(item) {
  const matched = categories.value.find(c => c.name === item.category_name)
  if (matched) {
    item.category_id = matched.id
    item.main_category = resolveCategoryMainName(matched)
  }
}

function removeItemRow(index) {
  form.value.items.splice(index, 1)
}

// Fetch Master Data on Mount
async function loadMasterData() {
  loadingMasters.value = true
  try {
    const [resMainCats, resCats, resYears, resProposal] = await Promise.all([
      apiClient.get('/main-categories'),
      apiClient.get('/categories'),
      apiClient.get('/fiscal-years'),
      isEditMode.value ? apiClient.get(`/tna/${props.editProposalId}`) : Promise.resolve(null)
    ])
    mainCategories.value = resMainCats.data.main_categories || []
    categories.value = resCats.data.categories || []
    fiscalYears.value = resYears.data.years || []

    if (!isEditMode.value) {
      const activeFy = fiscalYears.value.find(y => y.is_active)
      const availableFy = fiscalYears.value.find(y => (y.tna_proposals_count || 0) === 0 && y.status !== 'TUTUP_BUKU')
      if (activeFy && (activeFy.tna_proposals_count || 0) === 0) {
        form.value.year = activeFy.year
      } else if (availableFy) {
        form.value.year = availableFy.year
      } else if (resYears.data.active_year) {
        form.value.year = resYears.data.active_year
      }
    }

    if (isEditMode.value && resProposal?.data) {
      const { data } = resProposal
      const p = data.proposal
      editingProposal.value = p
      flowSteps.value = data.flowSteps || []
      currentStep.value = data.currentStep || null
      canApprove.value = Boolean(data.canApprove)

      form.value.year = p.year || 2026
      form.value.tna_status = p.tna_status || 'Aktif'
      form.value.minimum_regulator_investment = Number(p.minimum_regulator_investment) || 0
      form.value.strategic_objective = p.strategic_objective || ''
      form.value.department = p.department || 'Human Capital & Corporate Academy'

      if (p.attachment_name) {
        existingAttachment.value = {
          name: p.attachment_name,
          size: p.attachment_size,
          path: p.attachment_path
        }
      }

      if (p.items && p.items.length > 0) {
        form.value.items = p.items.map(it => {
          const catName = it.category_name || it.category?.name || 'Operasional & Layanan Perbankan'
          const matchedCat = categories.value.find(
            c => (it.category_id && Number(c.id) === Number(it.category_id)) || c.name === catName
          )
          return {
            main_category: resolveCategoryMainName(matchedCat || it.category),
            category_id: it.category_id || matchedCat?.id || null,
            category_name: catName,
            recommended_program: it.recommended_program || it.sub_category_name || 'Program Pelatihan',
            budget: Number(it.budget || it.estimated_cost) || 0,
            realization_amount: Number(it.realization_amount) || 0
          }
        })
      } else {
        form.value.items = []
      }
    } else {
      form.value.items = []
    }
  } catch (err) {
    feedback.value = {
      type: 'error',
      message: l('Failed to load category master data or proposal details.', 'Gagal memuat data master kategori atau rincian usulan.')
    }
  } finally {
    loadingMasters.value = false
  }
}

const fiscalYearSelectOptions = computed(() => {
  const list = isEditMode.value
    ? fiscalYears.value
    : fiscalYears.value.filter(fy => fy.status !== 'TUTUP_BUKU' || Number(fy.year) === Number(form.value.year))

  return list.map(fy => ({
    value: fy.year,
    label: `${fy.year} — ${fy.status === 'AKTIF' ? l('Active', 'Aktif') : (fy.status === 'PERENCANAAN' ? l('Planning', 'Perencanaan') : l('Closed / Inactive', 'Tutup Buku / Non-Aktif'))}`,
    subLabel: fy.status === 'AKTIF' ? l('Current Fiscal Year', 'Tahun Fiskal Berjalan') : `Status: ${fy.status}`
  }))
})

const tnaStatusOptions = computed(() => [
  { value: 'Aktif', label: l('Active (Available for Programs)', 'Aktif (Dapat Dirujuk Program)') },
  { value: 'Closed', label: l('Closed (Cycle Completed / Archive)', 'Ditutup (Siklus Selesai / Arsip)') }
])

const mainCategorySelectOptions = computed(() => {
  const activeMains = mainCategories.value.filter(m => m.is_active !== false)
  if (activeMains.length > 0) {
    return activeMains.map(m => {
      const count = activeCategories.value.filter(c =>
        (c.main_category_id && Number(c.main_category_id) === Number(m.id)) ||
        (resolveCategoryMainName(c).toLowerCase() === m.name.toLowerCase())
      ).length
      return {
        value: m.name,
        label: m.name,
        subLabel: [
          m.code ? `${l('Code:', 'Kode:')} ${m.code}` : null,
          `${count} ${l('Categories', 'Kategori')}`
        ].filter(Boolean).join(' • ')
      }
    })
  }
  const uniqueNames = [...new Set(activeCategories.value.map(c => resolveCategoryMainName(c)).filter(Boolean))]
  return uniqueNames.map(name => ({ value: name, label: name }))
})

const categorySelectOptions = computed(() => {
  return activeCategories.value.map(c => ({
    value: c.name,
    label: c.name,
    subLabel: [
      resolveCategoryMainName(c) ? `${l('Main:', 'Induk:')} ${resolveCategoryMainName(c)}` : null,
      c.code ? l(`Code: ${c.code}`, `Kode: ${c.code}`) : null
    ].filter(Boolean).join(' • ')
  }))
})

onMounted(() => {
  loadMasterData()
})

async function refreshEditWorkflow() {
  if (!props.editProposalId) return
  try {
    const { data } = await apiClient.get(`/tna/${props.editProposalId}`)
    if (data?.proposal) {
      editingProposal.value = data.proposal
      flowSteps.value = data.flowSteps || []
      currentStep.value = data.currentStep || null
      canApprove.value = Boolean(data.canApprove)
      form.value.tna_status = data.proposal.tna_status || form.value.tna_status
    }
    emit('refresh-list')
  } catch (err) {
    console.error('Failed to refresh TNA workflow state:', err)
  }
}

const showSubmitChoiceButtons = computed(() => {
  if (!isEditMode.value) return true
  const st = editingProposal.value?.status
  return ['DRAFT', 'REVISED'].includes(st)
})

async function submitForm(forceSubmit = null) {
  if (!form.value.year) {
    feedback.value = { type: 'error', message: l('Fiscal Year is required.', 'Tahun Anggaran wajib diisi.') }
    return
  }

  if (!isEditMode.value && isYearAlreadyRegistered.value) {
    feedback.value = {
      type: 'error',
      message: l(
        `Fiscal Year ${form.value.year} already has a registered TNA document. Only 1 Master TNA document is permitted per fiscal year.`,
        `Tahun Anggaran ${form.value.year} sudah memiliki dokumen TNA terdaftar. Dalam 1 tahun anggaran hanya terdapat 1 dokumen TNA Induk.`
      )
    }
    return
  }

  if (form.value.items.length === 0) {
    feedback.value = { type: 'error', message: l('At least 1 training program row must be included.', 'Minimal 1 baris program pelatihan harus dimasukkan.') }
    return
  }

  const ok = await confirmAction({
    title: isEditMode.value ? l('Update TNA Proposal?', 'Perbarui Usulan TNA?') : l('Save TNA Proposal?', 'Simpan Usulan TNA?'),
    message: l('Are you sure you want to save this TNA proposal?', 'Apakah Anda yakin ingin menyimpan data usulan TNA ini?'),
    confirmText: l('Yes, Save', 'Ya, Simpan'),
    variant: 'primary'
  })
  if (!ok) return

  isSubmitting.value = true
  feedback.value = { type: '', message: '' }

  try {
    const payloadItems = form.value.items.map(i => {
      const matchedCat = categories.value.find(c => c.name === i.category_name)
      return {
        category_id: i.category_id || matchedCat?.id || null,
        category_name: i.category_name,
        recommended_program: i.recommended_program,
        budget: Number(i.budget) || 0,
        realization_amount: Number(i.realization_amount) || 0
      }
    })

    const shouldSubmit = showSubmitChoiceButtons.value
      ? (forceSubmit !== null ? Boolean(forceSubmit) : true)
      : false

    const formData = new FormData()
    formData.append('year', form.value.year)
    formData.append('tna_status', form.value.tna_status || 'Aktif')
    formData.append('minimum_regulator_investment', form.value.minimum_regulator_investment || 0)
    formData.append('investment_projection', totalInvestment.value)
    formData.append('strategic_objective', form.value.strategic_objective)
    formData.append('department', form.value.department)
    formData.append('is_submit', shouldSubmit ? '1' : '0')

    if (selectedFile.value) {
      formData.append('attachment', selectedFile.value)
    }

    payloadItems.forEach((it, idx) => {
      if (it.category_id) {
        formData.append(`items[${idx}][category_id]`, it.category_id)
      }
      formData.append(`items[${idx}][category_name]`, it.category_name)
      formData.append(`items[${idx}][recommended_program]`, it.recommended_program)
      formData.append(`items[${idx}][budget]`, it.budget)
      formData.append(`items[${idx}][realization_amount]`, it.realization_amount)
    })

    const wasEdit = isEditMode.value
    let res
    if (wasEdit) {
      formData.append('_method', 'PUT')
      res = await apiClient.post(`/tna/${props.editProposalId}`, formData, {
        headers: { 'Content-Type': 'multipart/form-data' }
      })
    } else {
      res = await apiClient.post('/tna', formData, {
        headers: { 'Content-Type': 'multipart/form-data' }
      })
    }

    emit('created', {
      message: l('TNA document has been saved.', 'Dokumen TNA berhasil disimpan.'),
      proposal: res.data?.proposal || null,
      wasEdit
    })
  } catch (err) {
    const msg = err.response?.data?.message || l('Failed to save TNA proposal.', 'Gagal menyimpan usulan TNA.')
    feedback.value = { type: 'error', message: msg }
  } finally {
    isSubmitting.value = false
  }
}
</script>

<template>
  <div class="flex flex-col gap-6 w-full pb-12">

    <!-- Standard Subpage Header (Navigation) -->
    <SubpageHeader
      :back-label="$l('Back to TNA List', 'Kembali ke Daftar TNA')"
      :title="isEditMode ? $l(`Edit TNA Proposal - Fiscal Year ${form.year}`, `Ubah Usulan TNA - Tahun Anggaran ${form.year}`) : $l('New TNA Proposal Form (Annual Plan)', 'Formulir Usulan TNA Baru (Rencana Tahunan)')"
      :subtitle="$l('Bank-wide training needs planning and investment budget allocation', 'Perencanaan kebutuhan diklat dan alokasi pagu investasi bank-wide')"
      :badge="isEditMode ? $l('Edit Mode', 'Mode Ubah') : $l('1 Document per Year', '1 Dokumen per Tahun')"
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

    <!-- Loading State (Prevents empty-form flicker) -->
    <div v-if="loadingMasters" class="bg-white rounded-3xl p-12 text-center border border-gray-100 shadow-2xs">
      <div class="inline-block animate-spin w-8 h-8 border-4 border-[#0067AC] border-t-transparent rounded-full mb-3"></div>
      <p class="text-xs text-gray-500 font-semibold">{{ $l('Loading TNA proposal and master data...', 'Memuat data usulan TNA dan master...') }}</p>
    </div>

    <template v-else>
      <!-- HORIZONTAL MULTI-APPROVAL FLOW & APPROVAL ACTIONS (Visible in Edit Mode) -->
      <TnaApprovalWorkflowPanel
        v-if="isEditMode && editingProposal"
        :proposal="editingProposal"
        :flow-steps="flowSteps"
        :current-step="currentStep"
        :can-approve="canApprove"
        @updated="refreshEditWorkflow"
      />

      <!-- MAIN FORM CONTAINER: Create/Edit TNA -->
      <div class="bg-white rounded-3xl border border-gray-200/90 shadow-sm overflow-hidden">

      <!-- Form Body -->
      <div class="p-6 md:p-8 flex flex-col gap-6">

        <!-- Top 4 Fields matching Excel Mockup -->
        <div class="grid grid-cols-1 md:grid-cols-2 gap-5 bg-gray-50/70 p-5 rounded-2xl border border-gray-200">
          
          <!-- Field 1: Year & Status TNA -->
          <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <div>
              <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1.5 flex items-center justify-between">
                <span>{{ $l('Fiscal Year', 'Tahun Anggaran') }}</span>
                <span class="text-[10px] text-[#0067AC] font-semibold">{{ $l('Required', 'Wajib') }}</span>
              </label>
              <AppSearchableSelect
                v-model="form.year"
                :options="fiscalYearSelectOptions"
                :disabled="isEditMode || loadingMasters"
                :placeholder="$l('Select Fiscal Year...', 'Pilih Tahun Fiskal...')"
                :search-placeholder="$l('Search fiscal year...', 'Cari tahun fiskal...')"
                input-class="bg-white rounded-xl px-3 py-2.5 border-gray-300 font-bold text-gray-900"
              />
            </div>

            <div>
              <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1.5 flex items-center justify-between">
                <span>{{ $l('TNA Cycle Status', 'Status Siklus TNA') }}</span>
                <span class="text-[10px] font-bold" :class="form.tna_status === 'Aktif' ? 'text-emerald-600' : 'text-gray-500'">
                  {{ form.tna_status === 'Closed' ? $l('Closed', 'Ditutup') : $l('Active', 'Aktif') }}
                </span>
              </label>
              <AppSearchableSelect
                v-model="form.tna_status"
                :options="tnaStatusOptions"
                :placeholder="$l('Select Cycle Status...', 'Pilih Status Siklus...')"
                :search-placeholder="$l('Search cycle status...', 'Cari status siklus...')"
                input-class="bg-white rounded-xl px-3 py-2.5 border-gray-300 font-bold text-gray-900"
              />
            </div>
          </div>

          <!-- Field 2: Upload Document -->
          <div>
            <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1.5 flex items-center justify-between">
              <span>{{ $l('Upload Document', 'Unggah Dokumen') }}</span>
              <span class="text-[11px] text-gray-400 font-normal">{{ $l('Supporting TOR / Memo (PDF, DOCX)', 'TOR / Memo Pendukung (PDF, DOCX)') }}</span>
            </label>
            <div class="flex items-center gap-2">
              <input
                ref="fileInputRef"
                type="file"
                @change="onFileSelect"
                class="hidden"
                accept=".pdf,.docx,.doc,.xlsx,.xls"
              />
              <button
                type="button"
                @click="fileInputRef?.click()"
                class="px-4 py-2 rounded-xl bg-white hover:bg-gray-100 border border-gray-300 text-gray-700 font-bold text-xs shadow-2xs transition flex items-center gap-1.5 cursor-pointer shrink-0"
              >
                <FileUp class="w-3.5 h-3.5 text-[#0067AC]" />
                <span>{{ $l('Browse File', 'Pilih Berkas') }}</span>
              </button>

              <div class="flex-1 min-w-0">
                <div v-if="selectedFile" class="flex items-center justify-between bg-blue-50 px-3 py-1.5 rounded-xl border border-blue-200 text-xs text-[#0067AC]">
                  <span class="truncate font-semibold text-[11px]">{{ selectedFile.name }}</span>
                  <button @click="removeFile" type="button" class="text-rose-500 hover:text-rose-700 ml-1">
                    <X class="w-3.5 h-3.5" />
                  </button>
                </div>
                <div v-else-if="existingAttachment" class="flex items-center justify-between bg-gray-100 px-3 py-1.5 rounded-xl text-xs text-gray-700">
                  <span class="truncate font-semibold text-[11px]">{{ existingAttachment.name }}</span>
                  <span class="text-[10px] text-gray-400 shrink-0">{{ $l('(Saved)', '(Tersimpan)') }}</span>
                </div>
                <span v-else class="text-xs text-gray-400 italic">{{ $l('No file selected', 'Belum ada berkas dipilih') }}</span>
              </div>
            </div>
          </div>

          <!-- Field 3: Minimum Investment Projection Based on Regulator Statement -->
          <div>
            <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1.5 flex items-center justify-between">
              <span>{{ $l('Minimum Regulator Investment Projection', 'Proyeksi Investasi Minimum Regulasi') }}</span>
            </label>
            <AppNumberInput
              v-model="form.minimum_regulator_investment"
              prefix="Rp"
              placeholder="0"
            />
            <p class="text-[10px] text-gray-400 mt-1 font-mono">
              {{ $l('Banking Regulatory Allocation Rules', 'Ketentuan Alokasi & Regulasi Perbankan') }}
            </p>
          </div>

          <!-- Field 4: Investment (Projection) Total -->
          <div>
            <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1.5 flex items-center justify-between">
              <span>{{ $l('Investment (Projection) - Proposed Total', 'Proyeksi Investasi - Total Usulan') }}</span>
              <span class="text-[10px] text-emerald-600 font-bold">{{ $l('Auto Calculated', 'Kalkulasi Otomatis') }}</span>
            </label>
            <div class="bg-blue-50/80 px-4 py-2.5 rounded-xl border border-blue-200 flex items-center justify-between">
              <span class="text-xs font-bold text-gray-500">{{ $l('Total Projection:', 'Total Proyeksi:') }}</span>
              <span class="text-base font-extrabold text-[#0067AC] font-mono">
                {{ formatRupiah(totalInvestment) }}
              </span>
            </div>
            <p class="text-[10px] text-gray-400 mt-1">
              {{ $l(`Cumulative total across ${form.items.length} training programs below.`, `Akumulasi total dari ${form.items.length} program pelatihan di bawah.`) }}
            </p>
          </div>

        </div>

        <!-- Section 2: Items Table (Matching Excel Mockup) -->
        <div class="flex flex-col gap-3">
          <div class="flex items-center justify-between flex-wrap gap-2">
            <div>
              <h3 class="text-sm font-extrabold text-gray-900">{{ $l('Training Program & Budget Breakdown', 'Rincian Program Pelatihan & Anggaran') }}</h3>
              <p class="text-[11px] text-gray-500">{{ $l('Define training categories, program titles, and investment budget projections', 'Tentukan kategori diklat, judul program, dan pagu proyeksi investasi') }}</p>
            </div>

            <div class="flex items-center gap-2">
              <AppButton
                type="button"
                variant="outline"
                size="sm"
                @click="openImportModal"
                :title="$l('Import training program data from Excel/CSV file', 'Impor data program pelatihan dari berkas Excel/CSV')"
              >
                <span class="flex items-center gap-1.5">
                  <FileSpreadsheet class="w-3.5 h-3.5 text-emerald-600" />
                  {{ $l('Import CSV / Excel', 'Impor CSV / Excel') }}
                </span>
              </AppButton>
              <AppButton
                type="button"
                variant="primary"
                size="sm"
                icon="plus"
                @click="addItemRow"
              >
                {{ $l('Add Row', 'Tambah Baris') }}
              </AppButton>
            </div>
          </div>

          <!-- Standard Detail Table for Form Items -->
          <DetailTable :columns="itemColumns" show-numbering embedded>
            <template #tbody>
              <tr
                v-for="(item, idx) in form.items"
                :key="idx"
                class="hover:bg-blue-50/30 transition"
              >
                <!-- No -->
                <td class="py-2.5 px-3 text-center text-gray-400 font-bold font-mono text-[11px]">
                  {{ idx + 1 }}
                </td>

                <!-- Main Category (Master Data Select) -->
                <td class="py-2.5 px-3 min-w-[170px]">
                  <AppSearchableSelect
                    v-model="item.main_category"
                    :options="mainCategorySelectOptions"
                    clearable
                    @change="onMainCategoryChange(item)"
                    :placeholder="$l('All Main...', 'Semua Induk...')"
                    :search-placeholder="$l('Search main category...', 'Cari main category...')"
                    input-class="bg-white rounded-lg px-2.5 py-1.5 border-gray-200 font-bold text-[#0067AC]"
                  />
                </td>

                <!-- Category (Master Data Select, filtered by Main Category if picked) -->
                <td class="py-2.5 px-3 min-w-[210px]">
                  <AppSearchableSelect
                    v-model="item.category_name"
                    :options="getCategoryOptionsForRow(item)"
                    @change="onCategoryChange(item)"
                    :placeholder="$l('Select Training Category...', 'Pilih Kategori Diklat...')"
                    :search-placeholder="$l('Search category...', 'Cari kategori...')"
                    input-class="bg-white rounded-lg px-2.5 py-1.5 border-gray-200 font-semibold text-gray-800"
                  />
                </td>

                <!-- Training Program -->
                <td class="py-2.5 px-3">
                  <input
                    v-model="item.recommended_program"
                    type="text"
                    :placeholder="$l('Training program title / name...', 'Judul / nama program pelatihan...')"
                    class="w-full bg-white text-xs text-gray-800 rounded-lg px-3 py-1.5 border border-gray-200 focus:border-[#0067AC] focus:outline-none transition shadow-2xs placeholder:text-gray-300"
                  />
                </td>

                <!-- Investment (Projection) -->
                <td class="py-2.5 px-3 text-right">
                  <AppNumberInput
                    v-model="item.budget"
                    prefix="Rp"
                    size="sm"
                    align="right"
                    placeholder="0"
                  />
                </td>

                <!-- Action -->
                <td class="py-2.5 px-3 text-center">
                  <button
                    type="button"
                    @click="removeItemRow(idx)"
                    class="p-1 rounded-lg text-gray-400 hover:text-rose-600 hover:bg-rose-50 transition cursor-pointer"
                    :title="$l('Delete row', 'Hapus baris')"
                  >
                    <Trash2 class="w-3.5 h-3.5" />
                  </button>
                </td>
              </tr>

              <tr v-if="form.items.length === 0">
                <td colspan="6" class="py-8 text-center text-gray-400">
                  {{ $l('No program rows added yet. Click the "Add Row" button above.', 'Belum ada baris program. Klik tombol "Tambah Baris" di atas.') }}
                </td>
              </tr>
            </template>

            <!-- Table Footer -->
            <template #tfoot>
              <tr class="bg-[#f8faf9] border-t-2 border-gray-300 font-extrabold text-xs">
                <td colspan="4" class="py-3.5 px-4 text-right text-gray-800 uppercase tracking-wider">
                  {{ $l('Total Investment (Projection):', 'Total Proyeksi Investasi:') }}
                </td>
                <td class="py-3.5 px-4 text-right font-mono text-sm text-[#0067AC]">
                  {{ formatRupiah(totalInvestment) }}
                </td>
                <td></td>
              </tr>
            </template>
          </DetailTable>
        </div>

        <!-- Action Buttons: Save Draft / Submit Approval -->
        <div class="flex flex-wrap items-center justify-between gap-3 pt-4 border-t border-gray-200">
          <button
            type="button"
            @click="emit('back')"
            class="px-5 py-2.5 rounded-xl border border-gray-300 text-gray-600 hover:bg-gray-100 font-bold text-xs transition cursor-pointer"
          >
            {{ $t('common.cancel') }}
          </button>

          <div class="flex flex-wrap items-center gap-2.5">
            <button
              v-if="showSubmitChoiceButtons"
              type="button"
              @click="submitForm(false)"
              :disabled="isSubmitting"
              class="px-5 py-2.5 rounded-xl border border-gray-300 bg-white hover:bg-gray-50 text-gray-800 font-bold text-xs transition flex items-center gap-2 cursor-pointer disabled:opacity-50"
            >
              <Save class="w-4 h-4 text-gray-500" />
              <span>{{ isSubmitting ? $l('Saving...', 'Menyimpan...') : $l('Save as Draft', 'Simpan Draft') }}</span>
            </button>

            <button
              type="button"
              @click="submitForm(showSubmitChoiceButtons ? true : false)"
              :disabled="isSubmitting"
              class="px-8 py-2.5 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-extrabold text-xs shadow-md hover:shadow-lg transition flex items-center gap-2 cursor-pointer disabled:opacity-50"
            >
              <Save class="w-4 h-4" />
              <span>
                {{ isSubmitting
                  ? $l('Saving...', 'Menyimpan...')
                  : showSubmitChoiceButtons
                    ? $l('Save & Submit for Approval', 'Simpan & Ajukan Approval')
                    : $l('Save Changes', 'Simpan Perubahan') }}
              </span>
            </button>
          </div>
        </div>

      </div>

      </div>
    </template>

    <!-- ============================================================= -->
    <!-- MODAL: IMPORT EXCEL & DOWNLOAD TEMPLATE                       -->
    <!-- ============================================================= -->
    <div
      v-if="showImportModal"
      class="fixed inset-0 bg-slate-900/50 backdrop-blur-xs flex items-center justify-center p-4 z-50 animate-fadeIn"
      @click.self="showImportModal = false"
    >
      <div class="bg-white rounded-3xl max-w-2xl w-full shadow-2xl border border-gray-100 overflow-hidden flex flex-col max-h-[90vh]">
        <!-- Modal Header -->
        <div class="p-6 border-b border-gray-100 flex items-center justify-between bg-gradient-to-r from-emerald-50/40 via-white to-white">
          <div class="flex items-center gap-3">
            <div class="w-10 h-10 rounded-2xl bg-emerald-50 text-emerald-700 flex items-center justify-center border border-emerald-100 shadow-2xs">
              <FileSpreadsheet class="w-5 h-5" />
            </div>
            <div>
              <h3 class="font-extrabold text-sm text-gray-900">{{ $l('Import Training Programs & TNA Budget', 'Impor Program Pelatihan & Anggaran TNA') }}</h3>
              <p class="text-[11px] text-gray-500">{{ $l('Download the official template or upload a spreadsheet to populate the program table', 'Unduh templat resmi atau unggah berkas spreadsheet untuk mengisi tabel program') }}</p>
            </div>
          </div>
          <button
            type="button"
            @click="showImportModal = false"
            class="w-8 h-8 rounded-full text-gray-400 hover:text-gray-600 hover:bg-gray-100 flex items-center justify-center transition cursor-pointer"
          >
            <X class="w-4 h-4" />
          </button>
        </div>

        <!-- Modal Body (Scrollable) -->
        <div class="p-6 overflow-y-auto space-y-5 text-xs">
          <!-- Step 1: Download Template Card -->
          <div class="p-4 rounded-2xl bg-gradient-to-r from-[#0067AC]/5 via-blue-50/40 to-slate-50 border border-blue-100 flex flex-col sm:flex-row sm:items-center justify-between gap-3.5">
            <div class="space-y-1">
              <div class="flex items-center gap-2">
                <span class="px-2 py-0.5 rounded-full bg-[#0067AC] text-white text-[10px] font-bold uppercase tracking-wider">{{ $l('Step 1', 'Langkah 1') }}</span>
                <span class="font-bold text-gray-900">{{ $l('Download Official BWS Template', 'Unduh Format Templat Resmi BWS') }}</span>
              </div>
              <p class="text-[11px] text-gray-600 leading-relaxed">
                {{ $l('Use the standard template format with Category, Program, and Investment Budget columns for accurate auto-parsing.', 'Gunakan format templat standar dengan kolom Kategori Pelatihan, Program, dan Pagu Investasi agar data terbaca otomatis.') }}
              </p>
            </div>
            <div class="flex items-center gap-2 flex-wrap shrink-0">
              <button
                type="button"
                @click="downloadTemplate"
                class="inline-flex items-center justify-center gap-1.5 px-3.5 py-2.5 rounded-xl bg-white border border-blue-200 text-[#0067AC] hover:bg-blue-50 font-bold text-xs transition shadow-2xs hover:shadow-xs cursor-pointer"
              >
                <Download class="w-4 h-4 text-[#0067AC]" />
                <span>{{ $l('Download .xlsx', 'Unduh .xlsx') }}</span>
              </button>
              <button
                type="button"
                @click="downloadCsvTemplate"
                class="inline-flex items-center justify-center gap-1.5 px-3.5 py-2.5 rounded-xl bg-white border border-emerald-200 text-emerald-700 hover:bg-emerald-50 font-bold text-xs transition shadow-2xs hover:shadow-xs cursor-pointer"
              >
                <Download class="w-4 h-4 text-emerald-700" />
                <span>{{ $l('Download .csv', 'Unduh .csv') }}</span>
              </button>
            </div>
          </div>

          <!-- Step 2: Upload File Area -->
          <div class="space-y-2">
            <div class="flex items-center gap-2">
              <span class="px-2 py-0.5 rounded-full bg-gray-800 text-white text-[10px] font-bold uppercase tracking-wider">{{ $l('Step 2', 'Langkah 2') }}</span>
              <span class="font-bold text-gray-900">{{ $l('Upload Completed Spreadsheet File', 'Unggah Berkas Spreadsheet yang Sudah Diisi') }}</span>
            </div>

            <div
              @dragover.prevent
              @drop.prevent="handleFileDrop"
              @click="importFileInputRef?.click()"
              class="border-2 border-dashed rounded-2xl p-6 text-center cursor-pointer transition flex flex-col items-center justify-center gap-2"
              :class="importFile ? 'border-emerald-300 bg-emerald-50/30' : 'border-gray-200 hover:border-[#0067AC] bg-gray-50/50 hover:bg-blue-50/20'"
            >
              <input
                ref="importFileInputRef"
                type="file"
                accept=".xlsx, .xls, .csv"
                class="hidden"
                @change="handleImportFileChange"
              />

              <div
                class="w-12 h-12 rounded-2xl flex items-center justify-center"
                :class="importFile ? 'bg-emerald-100 text-emerald-700' : 'bg-blue-100/70 text-[#0067AC]'"
              >
                <FileSpreadsheet v-if="importFile" class="w-6 h-6" />
                <Upload v-else class="w-6 h-6" />
              </div>

              <div v-if="importFile" class="space-y-1">
                <p class="font-bold text-gray-900 text-xs">{{ importFile.name }}</p>
                <p class="text-[11px] text-gray-500 font-mono">{{ formatFileSize(importFile.size) }}</p>
                <p class="text-[10px] text-emerald-700 font-semibold flex items-center justify-center gap-1">
                  <CheckCircle2 class="w-3.5 h-3.5" /> {{ $l('File processed successfully. Click to replace.', 'Berkas berhasil diproses. Klik untuk mengganti.') }}
                </p>
              </div>
              <div v-else class="space-y-1">
                <p class="font-bold text-gray-700 text-xs">{{ $l('Drag & drop an Excel file here, or', 'Tarik & lepaskan berkas Excel di sini, atau') }} <span class="text-[#0067AC] underline font-semibold">{{ $l('Browse File', 'Pilih Berkas') }}</span></p>
                <p class="text-[10px] text-gray-400">{{ $l('Supports .xlsx, .xls, and .csv formats', 'Mendukung format .xlsx, .xls, dan .csv') }}</p>
              </div>
            </div>
          </div>

          <!-- Loading Spinner during parse -->
          <div v-if="isParsingExcel" class="p-3 text-center text-xs text-gray-500 animate-pulse">
            {{ $l('Reading and mapping training program rows...', 'Sedang membaca dan memetakan baris program pelatihan...') }}
          </div>

          <!-- Error Alert -->
          <div v-if="importError" class="p-3.5 rounded-xl bg-rose-50 text-rose-800 border border-rose-200 text-xs flex items-center gap-2">
            <AlertCircle class="w-4 h-4 text-rose-600 shrink-0" />
            <span>{{ importError }}</span>
          </div>

          <!-- Step 3: Parsed Preview -->
          <div v-if="parsedItems.length > 0" class="space-y-3 pt-1 border-t border-gray-100">
            <div class="flex items-center justify-between flex-wrap gap-2">
              <div class="flex items-center gap-2">
                <span class="px-2 py-0.5 rounded-full bg-emerald-600 text-white text-[10px] font-bold uppercase tracking-wider">{{ $l('Preview', 'Hasil Baca') }}</span>
                <span class="font-bold text-gray-900">{{ parsedItems.length }} {{ $l(parsedItems.length === 1 ? 'Training Program Detected' : 'Training Programs Detected', 'Program Pelatihan Terdeteksi') }}</span>
              </div>
              <span class="font-mono font-bold text-xs text-[#0067AC]">
                Total: {{ formatRupiah(parsedItemsTotal) }}
              </span>
            </div>

            <!-- Mode selector: Replace or Append -->
            <div class="grid grid-cols-2 gap-2 bg-gray-100 p-1 rounded-xl text-xs font-semibold">
              <button
                type="button"
                @click="importMode = 'replace'"
                class="py-1.5 px-3 rounded-lg transition text-center cursor-pointer"
                :class="importMode === 'replace' ? 'bg-white text-[#0067AC] shadow-2xs font-bold' : 'text-gray-500 hover:text-gray-800'"
              >
                {{ $l('Replace Entire Table', 'Ganti Seluruh Tabel') }}
              </button>
              <button
                type="button"
                @click="importMode = 'append'"
                class="py-1.5 px-3 rounded-lg transition text-center cursor-pointer"
                :class="importMode === 'append' ? 'bg-white text-[#0067AC] shadow-2xs font-bold' : 'text-gray-500 hover:text-gray-800'"
              >
                {{ $l('Append to Table', 'Tambahkan ke Tabel') }}
              </button>
            </div>

            <!-- Unmatched Category Warning -->
            <div v-if="unmatchedCategoryCount > 0" class="p-3 rounded-xl bg-amber-50 text-amber-800 border border-amber-200 text-[11px] flex items-start gap-2">
              <AlertCircle class="w-4 h-4 text-amber-600 shrink-0 mt-0.5" />
              <span>
                {{ $l(
                  `${unmatchedCategoryCount} row(s) do not match an active Master Category and will have no category ID linked. Please verify or map manually after applying.`,
                  `${unmatchedCategoryCount} baris tidak cocok dengan Master Kategori aktif dan tidak akan memiliki ID kategori. Harap periksa atau petakan secara manual setelah diterapkan.`
                ) }}
              </span>
            </div>

            <!-- Duplicate Title Warning in Append Mode -->
            <div v-if="importMode === 'append' && duplicateAppendCount > 0" class="p-3 rounded-xl bg-blue-50 text-blue-800 border border-blue-200 text-[11px] flex items-start gap-2">
              <AlertCircle class="w-4 h-4 text-blue-600 shrink-0 mt-0.5" />
              <span>
                {{ $l(
                  `${duplicateAppendCount} duplicate program title(s) already exist in the table and will be skipped when appending.`,
                  `${duplicateAppendCount} judul program duplikat sudah ada di tabel dan akan dilewati saat ditambahkan.`
                ) }}
              </span>
            </div>

            <!-- Preview Table -->
            <div class="overflow-x-auto rounded-xl border border-gray-200 max-h-48 overflow-y-auto">
              <table class="w-full text-left border-collapse text-[11px]">
                <thead class="sticky top-0 bg-[#F8FAFC] border-b border-gray-200 text-gray-500 font-bold uppercase tracking-wider text-[10px]">
                  <tr>
                    <th class="py-2 px-3 w-10 text-center">No</th>
                    <th class="py-2 px-3">{{ $l('Main Category', 'Main Category') }}</th>
                    <th class="py-2 px-3">{{ $l('Category', 'Kategori') }}</th>
                    <th class="py-2 px-3">{{ $l('Training Program', 'Program Pelatihan') }}</th>
                    <th class="py-2 px-3 text-right">{{ $l('Budget', 'Pagu') }}</th>
                  </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                  <tr v-for="(p, pIdx) in parsedItems" :key="pIdx" :class="p.category_unmatched ? 'bg-amber-50/40 hover:bg-amber-50/70' : 'hover:bg-blue-50/30'">
                    <td class="py-2 px-3 text-center text-gray-400 font-mono">{{ pIdx + 1 }}</td>
                    <td class="py-2 px-3 text-[#0067AC] font-bold truncate max-w-[110px]">{{ p.main_category || '-' }}</td>
                    <td class="py-2 px-3 text-gray-700 font-medium max-w-[160px]">
                      <div class="flex items-center gap-1.5">
                        <span class="truncate">{{ p.category_name }}</span>
                        <span v-if="p.category_unmatched" class="shrink-0 px-1.5 py-0.5 rounded bg-amber-100 text-amber-800 border border-amber-300 text-[9px] font-bold">
                          {{ $l('Unmatched', 'Tidak Cocok') }}
                        </span>
                      </div>
                    </td>
                    <td class="py-2 px-3 text-gray-900 font-medium">{{ p.recommended_program }}</td>
                    <td class="py-2 px-3 text-right font-mono text-gray-800 font-semibold">{{ formatRupiah(p.budget) }}</td>
                  </tr>
                </tbody>
              </table>
            </div>
          </div>
        </div>

        <!-- Modal Footer -->
        <div class="p-4 bg-gray-50 border-t border-gray-100 flex items-center justify-between">
          <button
            type="button"
            @click="showImportModal = false"
            class="px-4 py-2 rounded-xl text-gray-600 hover:bg-gray-200/60 font-bold text-xs transition cursor-pointer"
          >
            {{ $t('common.cancel') }}
          </button>

          <button
            type="button"
            @click="applyImportedItems"
            :disabled="parsedItems.length === 0"
            class="px-5 py-2 rounded-xl bg-[#0067AC] hover:bg-[#00528c] text-white font-bold text-xs shadow-xs transition flex items-center gap-2 cursor-pointer disabled:opacity-40 disabled:cursor-not-allowed"
          >
            <CheckCircle2 class="w-4 h-4" />
            <span>{{ $l(`Apply to TNA Table (${parsedItems.length} Programs)`, `Terapkan ke Tabel TNA (${parsedItems.length} Program)`) }}</span>
          </button>
        </div>
      </div>
    </div>

  </div>
</template>
