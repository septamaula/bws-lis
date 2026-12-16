<script setup>
import { ref, computed, onMounted } from 'vue'
import * as XLSX from 'xlsx'
import {
  FileSpreadsheet,
  Search,
  CheckCircle2,
  XCircle,
  Edit3,
  Upload,
  Download,
  FileCheck2,
  AlertTriangle,
  Plus,
  RefreshCw,
  CheckSquare,
  ShieldCheck,
  X
} from 'lucide-vue-next'
import apiClient from '@/api/client'
import { useAuthStore } from '@/stores/auth'
import SubpageHeader from '@/components/SubpageHeader.vue'
import AppNumberInput from '@/components/AppNumberInput.vue'
import { useI18n } from '@/i18n'

const { l } = useI18n()
const auth = useAuthStore()
const canApproveL1 = computed(() => auth.hasPermission('approvals/payment_l1') || auth.hasPermission('transaction/checker_approve'))

const props = defineProps({
  initialSuccessMessage: {
    type: String,
    default: ''
  }
})

const emit = defineEmits(['back', 'open-payment-form', 'open-create-payment', 'refresh-list'])

const loading = ref(false)
const processing = ref(false)
const details = ref([])
const stats = ref({
  total_count: 0,
  pending_lnd_count: 0,
  approved_1_count: 0,
  in_payment_form_count: 0,
  approved_final_count: 0,
  rejected_count: 0,
  total_transfer_sum: 0,
  ready_for_pf_sum: 0
})

const searchQuery = ref('')
const statusFilter = ref('ALL')
const selectedIds = ref([])
const feedbackMsg = ref(props.initialSuccessMessage || '')
const errorMsg = ref('')

// Edit Row Modal
const showEditModal = ref(false)
const editForm = ref(null)

// Create Payment Form Modal
const showCreatePfModal = ref(false)
const pfForm = ref({
  form_date: new Date().toISOString().slice(0, 10),
  title: '',
  notes: '',
  submit_for_final: true
})

// Import Excel Preview Modal
const showImportModal = ref(false)
const importLoading = ref(false)
const importPreview = ref(null)
const importRowsPayload = ref([])
const fileInputRef = ref(null)

function formatRupiah(num) {
  return new Intl.NumberFormat('id-ID', {
    style: 'currency',
    currency: 'IDR',
    maximumFractionDigits: 0
  }).format(Number(num || 0))
}

function statusBadgeClass(st) {
  if (st === 'PENDING_LND') return 'bg-amber-50 text-amber-800 border-amber-200'
  if (st === 'APPROVED_1') return 'bg-blue-50 text-[#0067AC] border-blue-200'
  if (st === 'IN_PAYMENT_FORM') return 'bg-indigo-50 text-indigo-800 border-indigo-200'
  if (st === 'APPROVED_FINAL') return 'bg-emerald-50 text-emerald-800 border-emerald-200'
  if (st === 'REJECTED') return 'bg-rose-50 text-rose-700 border-rose-200'
  return 'bg-gray-100 text-gray-700 border-gray-200'
}

function statusLabel(st) {
  if (st === 'PENDING_LND') return l('Pending L&D (Approval 1)', 'Menunggu Validasi L&D')
  if (st === 'APPROVED_1') return l('Validated L&D (Ready)', 'Valid L&D (Siap Realisasi)')
  if (st === 'IN_PAYMENT_FORM') return l('In Payment Realization', 'Masuk Realisasi Pembayaran')
  if (st === 'APPROVED_FINAL') return l('Final Approved (Kadiv)', 'Disetujui Final (Kadiv)')
  if (st === 'REJECTED') return l('Rejected', 'Ditolak')
  return st
}

async function fetchDetails() {
  loading.value = true
  errorMsg.value = ''
  try {
    const params = {}
    if (statusFilter.value !== 'ALL') params.validation_status = statusFilter.value
    if (searchQuery.value.trim()) params.search = searchQuery.value.trim()
    const { data } = await apiClient.get('/payment-details', { params })
    details.value = data.details || []
    if (data.stats) stats.value = data.stats
    selectedIds.value = []
  } catch (err) {
    errorMsg.value = err.response?.data?.message || l('Failed to load payment details.', 'Gagal memuat daftar payment detail.')
  } finally {
    loading.value = false
  }
}

onMounted(() => {
  fetchDetails()
})

const selectedObjects = computed(() =>
  details.value.filter(d => selectedIds.value.includes(d.id))
)

const selectedPendingCount = computed(() =>
  selectedObjects.value.filter(d => d.validation_status === 'PENDING_LND').length
)

const selectedApproved1Count = computed(() =>
  selectedObjects.value.filter(d => d.validation_status === 'APPROVED_1').length
)

const selectedApproved1Sum = computed(() =>
  selectedObjects.value
    .filter(d => d.validation_status === 'APPROVED_1')
    .reduce((acc, d) => acc + Number(d.total_transfer || d.amount || 0), 0)
)

const allChecked = computed(() =>
  details.value.length > 0 && details.value.every(d => selectedIds.value.includes(d.id))
)

function toggleSelectAll() {
  if (allChecked.value) {
    selectedIds.value = []
  } else {
    selectedIds.value = details.value.map(d => d.id)
  }
}

function toggleSelectRow(id) {
  if (selectedIds.value.includes(id)) {
    selectedIds.value = selectedIds.value.filter(x => x !== id)
  } else {
    selectedIds.value = [...selectedIds.value, id]
  }
}

async function validateSingle(row, decision) {
  const actionLabel = decision === 'APPROVE'
    ? l('Approve (Approval 1 L&D)', 'Validasi (Approval 1 L&D)')
    : l('Reject', 'Tolak')
  if (!window.confirm(`${actionLabel} #${row.detail_number} (${row.acc_name} • ${formatRupiah(row.total_transfer)})?`)) {
    return
  }
  processing.value = true
  errorMsg.value = ''
  feedbackMsg.value = ''
  try {
    const { data } = await apiClient.post(`/payment-details/${row.id}/validate`, { decision })
    feedbackMsg.value = data.message || 'Status updated.'
    await fetchDetails()
    emit('refresh-list')
  } catch (err) {
    errorMsg.value = err.response?.data?.message || l('Failed to validate item.', 'Gagal memvalidasi item.')
  } finally {
    processing.value = false
  }
}

async function bulkValidate(decision) {
  const ids = selectedObjects.value
    .filter(d => !['IN_PAYMENT_FORM', 'APPROVED_FINAL'].includes(d.validation_status))
    .map(d => d.id)
  if (ids.length === 0) return
  if (!window.confirm(l(`Process Approval 1 (${decision}) for ${ids.length} selected row(s)?`, `Proses Approval 1 (${decision}) untuk ${ids.length} item terpilih?`))) {
    return
  }
  processing.value = true
  errorMsg.value = ''
  feedbackMsg.value = ''
  try {
    const { data } = await apiClient.post('/payment-details/bulk-validate', {
      detail_ids: ids,
      decision
    })
    feedbackMsg.value = data.message
    await fetchDetails()
    emit('refresh-list')
  } catch (err) {
    errorMsg.value = err.response?.data?.message || l('Bulk validation failed.', 'Gagal validasi massal.')
  } finally {
    processing.value = false
  }
}

function openEditModal(row) {
  editForm.value = {
    id: row.id,
    detail_number: row.detail_number,
    cls_code: row.cls_code,
    category: row.category,
    amount: Number(row.amount || 0),
    nik_or_acc_no: row.nik_or_acc_no || '',
    acc_name: row.acc_name || '',
    bank_name: row.bank_name || '',
    invoice_number: row.invoice_number || '',
    remarks: row.remarks || '',
    dpp_amount: Number(row.dpp_amount ?? row.amount ?? 0),
    ppn_amount: Number(row.ppn_amount || 0),
    pph_amount: Number(row.pph_amount || 0),
    total_transfer: Number(row.total_transfer ?? row.amount ?? 0),
    payment_code: row.payment_code || ''
  }
  showEditModal.value = true
}

function recalcEditTransfer() {
  if (!editForm.value) return
  editForm.value.total_transfer = Math.max(
    0,
    Number(editForm.value.dpp_amount || 0) + Number(editForm.value.ppn_amount || 0) - Number(editForm.value.pph_amount || 0)
  )
}

async function saveEditModal() {
  if (!editForm.value) return
  processing.value = true
  errorMsg.value = ''
  try {
    const { data } = await apiClient.put(`/payment-details/${editForm.value.id}`, editForm.value)
    feedbackMsg.value = data.message
    showEditModal.value = false
    await fetchDetails()
  } catch (err) {
    errorMsg.value = err.response?.data?.message || l('Failed to update row.', 'Gagal menyimpan perubahan item.')
  } finally {
    processing.value = false
  }
}

function openCreatePaymentFormModal() {
  pfForm.value = {
    form_date: new Date().toISOString().slice(0, 10),
    title: '',
    notes: '',
    submit_for_final: true
  }
  showCreatePfModal.value = true
}

async function submitCreatePaymentForm() {
  const readyIds = selectedObjects.value
    .filter(d => d.validation_status === 'APPROVED_1')
    .map(d => d.id)
  if (readyIds.length === 0) return

  processing.value = true
  errorMsg.value = ''
  try {
    const { data } = await apiClient.post('/payment-forms', {
      payment_detail_ids: readyIds,
      ...pfForm.value
    })
    showCreatePfModal.value = false
    feedbackMsg.value = data.message
    await fetchDetails()
    emit('refresh-list')
    if (data.form?.id) {
      emit('open-payment-form', data.form.id)
    }
  } catch (err) {
    errorMsg.value = err.response?.data?.message || l('Failed to generate Payment Form.', 'Gagal membuat Payment Form.')
  } finally {
    processing.value = false
  }
}

function exportCfExcel(isTemplate = false) {
  const rows = isTemplate
    ? [
        [
          'No', 'Payment ID', 'PIC', 'Date', 'CLS ID', 'Program ID', 'Program Name', 'Category',
          'Amount', 'NIK/Acc No', 'Acc Name', 'Remarks', 'Harga Dasar', 'Ppn', 'Pph', 'Total Transfer', 'Payment Code', 'Check'
        ],
        [
          '03797', '', 'Salma', new Date().toISOString().slice(0, 10), 'CLS-2026-D26001-B1', 'D26_001',
          'Fundamental of Corporate Credit Training', 'Business Trip Allowance',
          200000, '100120023003', 'Nama Peserta', 'Reimburse uang saku batch 1',
          200000, 0, 0, 200000, 'RS132', ''
        ]
      ]
    : [
        ['Payment Detail', '', 'Memo Payment Learning & Development Division'],
        [],
        [
          'No', 'Payment ID', 'PIC', 'Date', 'CLS ID', 'Program ID', 'Program Name', 'Category',
          'Amount', 'NIK/Acc No', 'Acc Name', 'Remarks', 'Harga Dasar', 'Ppn', 'Pph', 'Total Transfer', 'Payment Code', 'Check', 'Status'
        ],
        ...details.value.map(d => [
          d.detail_number,
          d.payment_id_code || '',
          d.pic_name || '',
          d.transaction_date ? String(d.transaction_date).slice(0, 10) : '',
          d.cls_code || '',
          d.program_code || '',
          d.program_name || '',
          d.category || '',
          Number(d.amount || 0),
          d.nik_or_acc_no || '',
          d.acc_name || '',
          d.remarks || '',
          Number(d.dpp_amount || 0),
          Number(d.ppn_amount || 0),
          Number(d.pph_amount || 0),
          Number(d.total_transfer || 0),
          d.payment_code || '',
          d.check_key || '',
          d.validation_status || ''
        ])
      ]

  const wb = XLSX.utils.book_new()
  const ws = XLSX.utils.aoa_to_sheet(rows)
  XLSX.utils.book_append_sheet(wb, ws, 'CF')
  XLSX.writeFile(wb, isTemplate ? 'Template_Payment_Details_CF.xlsx' : `Payment_Details_CF_${new Date().toISOString().slice(0, 10)}.xlsx`)
}

function triggerImportFile() {
  fileInputRef.value?.click()
}

async function handleImportFileChange(e) {
  const file = e.target?.files?.[0]
  if (!file) return
  e.target.value = ''

  importLoading.value = true
  errorMsg.value = ''
  try {
    const buffer = await file.arrayBuffer()
    const wb = XLSX.read(buffer, { type: 'array' })
    const sheetName = wb.SheetNames.find(n => n.toUpperCase() === 'CF') || wb.SheetNames[0]
    const sheet = wb.Sheets[sheetName]
    const aoa = XLSX.utils.sheet_to_json(sheet, { header: 1, defval: '' })

    // Find header row containing CLS ID or Category or Amount
    let headerIdx = aoa.findIndex(r =>
      r.some(c => String(c).toLowerCase().includes('cls id')) ||
      (r.some(c => String(c).toLowerCase() === 'category') && r.some(c => String(c).toLowerCase() === 'amount'))
    )
    if (headerIdx < 0) headerIdx = 0

    const headers = aoa[headerIdx].map(h => String(h || '').trim().toLowerCase())
    const colIdx = (candidates) => {
      for (const cand of candidates) {
        const idx = headers.findIndex(h => h.includes(cand))
        if (idx >= 0) return idx
      }
      return -1
    }

    const idxNo = colIdx(['no'])
    const idxPayId = colIdx(['payment id'])
    const idxPic = colIdx(['pic'])
    const idxDate = colIdx(['date'])
    const idxCls = colIdx(['cls id', 'class id'])
    const idxProgId = colIdx(['program id'])
    const idxProgName = colIdx(['program name'])
    const idxCat = colIdx(['category', 'pembayaran'])
    const idxAmt = colIdx(['amount'])
    const idxNik = colIdx(['nik/acc', 'nik', 'acc no', 'account number'])
    const idxAccName = colIdx(['acc name', 'account name'])
    const idxRemarks = colIdx(['remarks', 'keterangan'])
    const idxDpp = colIdx(['harga dasar', 'dpp'])
    const idxPpn = colIdx(['ppn'])
    const idxPph = colIdx(['pph'])
    const idxTransfer = colIdx(['total transfer', 'transfer amount'])
    const idxPayCode = colIdx(['payment code'])
    const idxCheck = colIdx(['check'])

    const parsed = []
    for (let i = headerIdx + 1; i < aoa.length; i++) {
      const r = aoa[i]
      if (!r || r.every(cell => String(cell ?? '').trim() === '')) continue
      const clsCode = idxCls >= 0 ? String(r[idxCls] ?? '').trim() : ''
      const progCode = idxProgId >= 0 ? String(r[idxProgId] ?? '').trim() : ''
      const amt = idxAmt >= 0 ? Number(r[idxAmt] || 0) : 0
      if (!clsCode && !progCode && amt <= 0) continue

      parsed.push({
        row_no: i + 1,
        detail_number: idxNo >= 0 ? String(r[idxNo] ?? '').trim() : '',
        payment_id_code: idxPayId >= 0 ? String(r[idxPayId] ?? '').trim() : '',
        pic_name: idxPic >= 0 ? String(r[idxPic] ?? '').trim() : '',
        transaction_date: idxDate >= 0 ? String(r[idxDate] ?? '').trim() : '',
        cls_code: clsCode,
        program_code: progCode,
        program_name: idxProgName >= 0 ? String(r[idxProgName] ?? '').trim() : '',
        category: idxCat >= 0 ? String(r[idxCat] ?? '').trim() : 'Miscellaneous',
        amount: amt,
        nik_or_acc_no: idxNik >= 0 ? String(r[idxNik] ?? '').trim() : '',
        acc_name: idxAccName >= 0 ? String(r[idxAccName] ?? '').trim() : '',
        remarks: idxRemarks >= 0 ? String(r[idxRemarks] ?? '').trim() : '',
        dpp_amount: idxDpp >= 0 ? Number(r[idxDpp] || 0) : amt,
        ppn_amount: idxPpn >= 0 ? Number(r[idxPpn] || 0) : 0,
        pph_amount: idxPph >= 0 ? Number(r[idxPph] || 0) : 0,
        total_transfer: idxTransfer >= 0 ? Number(r[idxTransfer] || 0) : amt,
        payment_code: idxPayCode >= 0 ? String(r[idxPayCode] ?? '').trim() : '',
        check_key: idxCheck >= 0 ? String(r[idxCheck] ?? '').trim() : ''
      })
    }

    if (parsed.length === 0) {
      errorMsg.value = l('No valid rows found in Excel sheet.', 'Tidak ada baris valid yang ditemukan di file Excel.')
      return
    }

    importRowsPayload.value = parsed
    const { data } = await apiClient.post('/payment-details/import', {
      mode: 'preview',
      rows: parsed
    })
    importPreview.value = data
    showImportModal.value = true
  } catch (err) {
    errorMsg.value = err.response?.data?.message || l('Failed to parse/preview Excel file.', 'Gagal membaca / preview file Excel.')
  } finally {
    importLoading.value = false
  }
}

async function commitImportExcel() {
  if (!importRowsPayload.value.length) return
  importLoading.value = true
  errorMsg.value = ''
  try {
    const { data } = await apiClient.post('/payment-details/import', {
      mode: 'commit',
      rows: importRowsPayload.value
    })
    showImportModal.value = false
    feedbackMsg.value = data.message
    await fetchDetails()
  } catch (err) {
    errorMsg.value = err.response?.data?.message || l('Failed to import Payment Details.', 'Gagal commit import Payment Details.')
  } finally {
    importLoading.value = false
  }
}
</script>

<template>
  <div class="space-y-5">
    <SubpageHeader
      :back-label="$l('Back to Payment Submission', 'Kembali ke Pengajuan Pembayaran')"
      :title="$l('Payment Details', 'Detail Pembayaran')"
      :badge="$l('Approval 1 L&D Ops • Anti-Double Validation', 'Validasi Approval 1 L&D • Kontrol Anti-Double')"
      :subtitle="$l('Inspect every PIC/participant line 1-by-1, edit DPP/PPN/PPh & Payment Code (RS), validate (Approval 1 L&D), then combine validated rows into Payment Realization.', 'Validasi rincian pembayaran satu per satu, lengkapi DPP/PPN/PPh & Kode Pembayaran (RS), lakukan Approval 1 L&D, lalu gabungkan ke Realisasi Pembayaran untuk Persetujuan Final Kadiv.')"
      @back="emit('back')"
    />

    <div v-if="feedbackMsg" class="p-3.5 rounded-2xl bg-emerald-50 border border-emerald-200 text-emerald-800 text-xs font-bold flex items-center gap-2">
      <CheckCircle2 class="w-4 h-4 text-emerald-600 shrink-0" />
      <span>{{ feedbackMsg }}</span>
    </div>

    <div v-if="errorMsg" class="p-3.5 rounded-2xl bg-rose-50 border border-rose-200 text-rose-800 text-xs font-bold flex items-center gap-2">
      <AlertTriangle class="w-4 h-4 text-rose-600 shrink-0" />
      <span>{{ errorMsg }}</span>
    </div>

    <!-- Top Metrics Strip -->
    <div class="grid grid-cols-2 md:grid-cols-5 gap-3">
      <div class="bg-white rounded-2xl p-4 border border-gray-100 shadow-2xs">
        <span class="text-[10px] font-bold uppercase text-gray-400">{{ $l('Pending L&D (Approval 1)', 'Menunggu L&D (App 1)') }}</span>
        <p class="text-xl font-extrabold text-amber-600 mt-0.5">{{ stats.pending_lnd_count }}</p>
      </div>
      <div class="bg-white rounded-2xl p-4 border border-gray-100 shadow-2xs">
        <span class="text-[10px] font-bold uppercase text-gray-400">{{ $l('Validated L&D (Ready)', 'Valid L&D (Siap Realisasi)') }}</span>
        <p class="text-xl font-extrabold text-[#0067AC] mt-0.5">{{ stats.approved_1_count }}</p>
        <p class="text-[10px] font-mono font-bold text-[#0067AC]">{{ formatRupiah(stats.ready_for_pf_sum) }}</p>
      </div>
      <div class="bg-white rounded-2xl p-4 border border-gray-100 shadow-2xs">
        <span class="text-[10px] font-bold uppercase text-gray-400">{{ $l('In Payment Realization', 'Masuk Realisasi Pembayaran') }}</span>
        <p class="text-xl font-extrabold text-indigo-700 mt-0.5">{{ stats.in_payment_form_count }}</p>
      </div>
      <div class="bg-white rounded-2xl p-4 border border-gray-100 shadow-2xs">
        <span class="text-[10px] font-bold uppercase text-gray-400">{{ $l('Final Approved (Kadiv)', 'Final Approved (Kadiv)') }}</span>
        <p class="text-xl font-extrabold text-emerald-700 mt-0.5">{{ stats.approved_final_count }}</p>
      </div>
      <div class="bg-white rounded-2xl p-4 border border-gray-100 shadow-2xs">
        <span class="text-[10px] font-bold uppercase text-gray-400">{{ $l('Total Active Transfer', 'Total Transfer Aktif') }}</span>
        <p class="text-lg font-extrabold font-mono text-gray-900 mt-0.5">{{ formatRupiah(stats.total_transfer_sum) }}</p>
      </div>
    </div>

    <!-- Action & Filter Toolbar -->
    <div class="bg-white rounded-3xl p-4 border border-gray-100 shadow-2xs space-y-3">
      <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="flex flex-wrap items-center gap-2 flex-1 min-w-[260px]">
          <div class="relative flex-1 max-w-sm">
            <Search class="w-4 h-4 text-gray-400 absolute left-3 top-1/2 -translate-y-1/2" />
            <input
              v-model="searchQuery"
              @keyup.enter="fetchDetails"
              type="text"
              :placeholder="$l('Search No, Realization, PIC, CLS ID, Program, NIK/Acc, RS...', 'Cari No, Realisasi, PIC, CLS ID, Program, Rekening, RS...')"
              class="w-full pl-9 pr-3 py-2 rounded-xl bg-[#f4f6f5] border border-gray-200 text-xs focus:bg-white focus:border-[#0067AC] focus:outline-none"
            />
          </div>
          <select
            v-model="statusFilter"
            @change="fetchDetails"
            class="px-3 py-2 rounded-xl bg-[#f4f6f5] border border-gray-200 text-xs font-bold text-gray-700"
          >
            <option value="ALL">{{ $l('All Statuses', 'Semua Status') }}</option>
            <option value="PENDING_LND">{{ $l('Pending L&D (Approval 1)', 'Menunggu L&D (Approval 1)') }}</option>
            <option value="APPROVED_1">{{ $l('Validated L&D (Ready)', 'Valid L&D (Siap Realisasi)') }}</option>
            <option value="IN_PAYMENT_FORM">{{ $l('In Payment Realization', 'Masuk Realisasi Pembayaran') }}</option>
            <option value="APPROVED_FINAL">{{ $l('Final Approved', 'Final Approved') }}</option>
            <option value="REJECTED">{{ $l('Rejected', 'Ditolak') }}</option>
          </select>
          <button type="button" @click="fetchDetails" class="px-3 py-2 rounded-xl bg-gray-100 hover:bg-gray-200 text-xs font-bold text-gray-700 cursor-pointer flex items-center gap-1">
            <RefreshCw class="w-3.5 h-3.5" :class="loading ? 'animate-spin' : ''" />
            <span>{{ $l('Refresh', 'Muat Ulang') }}</span>
          </button>
        </div>

        <div class="flex flex-wrap items-center gap-2">
          <input ref="fileInputRef" type="file" accept=".xlsx,.xls" class="hidden" @change="handleImportFileChange" />
          <button type="button" @click="exportCfExcel(true)" class="px-3 py-2 rounded-xl bg-gray-100 hover:bg-gray-200 text-gray-700 font-bold text-xs cursor-pointer flex items-center gap-1.5">
            <Download class="w-3.5 h-3.5" />
            <span>Template .xlsx</span>
          </button>
          <button type="button" @click="triggerImportFile" :disabled="importLoading" class="px-3.5 py-2 rounded-xl bg-blue-50 hover:bg-blue-100 text-[#0067AC] font-bold text-xs cursor-pointer flex items-center gap-1.5">
            <Upload class="w-3.5 h-3.5" />
            <span>{{ importLoading ? $l('Parsing...', 'Membaca...') : $l('Import Excel', 'Import Excel') }}</span>
          </button>
          <button type="button" @click="exportCfExcel(false)" class="px-3.5 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-bold text-xs cursor-pointer flex items-center gap-1.5">
            <FileSpreadsheet class="w-3.5 h-3.5" />
            <span>{{ $l('Export .xlsx', 'Export .xlsx') }}</span>
          </button>
          <button type="button" @click="emit('open-create-payment')" class="px-3.5 py-2 rounded-xl bg-[#0067AC] hover:bg-[#00528c] text-white font-bold text-xs cursor-pointer flex items-center gap-1.5">
            <Plus class="w-3.5 h-3.5" />
            <span>{{ $l('Create Payment', 'Buat Pembayaran') }}</span>
          </button>
        </div>
      </div>

      <!-- Bulk Action Strip -->
      <div v-if="selectedIds.length > 0" class="p-3 rounded-2xl bg-[#EBF4FC] border border-blue-200 flex flex-wrap items-center justify-between gap-2 text-xs">
        <div class="flex items-center gap-2 font-bold text-[#002855]">
          <CheckSquare class="w-4 h-4 text-[#0067AC]" />
          <span>{{ selectedIds.length }} {{ $l('row(s) selected', 'baris dipilih') }}</span>
          <span v-if="selectedApproved1Count > 0" class="px-2 py-0.5 rounded-full bg-white text-[#0067AC] font-mono">
            {{ selectedApproved1Count }} Ready ({{ formatRupiah(selectedApproved1Sum) }})
          </span>
        </div>

        <div class="flex flex-wrap items-center gap-2">
          <button
            v-if="selectedPendingCount > 0 && canApproveL1"
            type="button"
            @click="bulkValidate('APPROVE')"
            :disabled="processing"
            class="px-3.5 py-1.5 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-bold cursor-pointer flex items-center gap-1.5"
          >
            <CheckCircle2 class="w-3.5 h-3.5" />
            <span>{{ $l(`Validate L&D App 1 (${selectedPendingCount})`, `Validasi L&D App 1 (${selectedPendingCount})`) }}</span>
          </button>
          <button
            v-if="selectedPendingCount > 0 && canApproveL1"
            type="button"
            @click="bulkValidate('REJECT')"
            :disabled="processing"
            class="px-3 py-1.5 rounded-xl bg-rose-600 hover:bg-rose-700 text-white font-bold cursor-pointer flex items-center gap-1.5"
          >
            <XCircle class="w-3.5 h-3.5" />
            <span>{{ $l('Reject Selected', 'Tolak Terpilih') }}</span>
          </button>
          <button
            v-if="selectedApproved1Count > 0"
            type="button"
            @click="openCreatePaymentFormModal"
            :disabled="processing"
            class="px-4 py-1.5 rounded-xl bg-[#002855] hover:bg-[#001d3d] text-white font-extrabold cursor-pointer flex items-center gap-1.5 shadow-sm"
          >
            <FileCheck2 class="w-3.5 h-3.5 text-sky-300" />
            <span>{{ $l(`Create Payment Realization (${selectedApproved1Count})`, `Buat Realisasi Pembayaran (${selectedApproved1Count})`) }}</span>
          </button>
        </div>
      </div>
    </div>

    <!-- Main CF Table -->
    <div class="bg-white rounded-3xl border border-gray-200 shadow-2xs overflow-hidden">
      <div class="overflow-x-auto">
        <table class="w-full text-[11px] whitespace-nowrap">
          <thead class="bg-[#8DA9DB]/30 text-gray-900 font-extrabold border-b border-gray-300">
            <tr>
              <th class="px-2.5 py-2.5 text-center">
                <input type="checkbox" :checked="allChecked" @change="toggleSelectAll" class="rounded text-[#0067AC]" />
              </th>
              <th class="px-2.5 py-2.5 text-left">No</th>
              <th class="px-2.5 py-2.5 text-left">Payment ID</th>
              <th class="px-2.5 py-2.5 text-left">PIC</th>
              <th class="px-2.5 py-2.5 text-left">Date</th>
              <th class="px-2.5 py-2.5 text-left">CLS ID</th>
              <th class="px-2.5 py-2.5 text-left">Program ID</th>
              <th class="px-2.5 py-2.5 text-left">Program Name</th>
              <th class="px-2.5 py-2.5 text-left">Category</th>
              <th class="px-2.5 py-2.5 text-right">Amount</th>
              <th class="px-2.5 py-2.5 text-left">NIK/Acc No</th>
              <th class="px-2.5 py-2.5 text-left">Acc Name</th>
              <th class="px-2.5 py-2.5 text-left">Remarks</th>
              <th class="px-2.5 py-2.5 text-right">Harga Dasar</th>
              <th class="px-2.5 py-2.5 text-right">Ppn</th>
              <th class="px-2.5 py-2.5 text-right">Pph</th>
              <th class="px-2.5 py-2.5 text-right">Total Transfer</th>
              <th class="px-2.5 py-2.5 text-left">Payment Code</th>
              <th class="px-2.5 py-2.5 text-left">Check</th>
              <th class="px-2.5 py-2.5 text-center">Status (App 1)</th>
              <th class="px-2.5 py-2.5 text-center">Actions</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-gray-100">
            <tr
              v-for="row in details"
              :key="row.id"
              class="hover:bg-blue-50/40 transition"
              :class="selectedIds.includes(row.id) ? 'bg-blue-50/60' : ''"
            >
              <td class="px-2.5 py-2 text-center">
                <input
                  type="checkbox"
                  :checked="selectedIds.includes(row.id)"
                  @change="toggleSelectRow(row.id)"
                  class="rounded text-[#0067AC]"
                />
              </td>
              <td class="px-2.5 py-2 font-mono font-bold text-gray-800">{{ row.detail_number }}</td>
              <td class="px-2.5 py-2">
                <button
                  v-if="row.payment_form_id"
                  type="button"
                  @click="emit('open-payment-form', row.payment_form_id)"
                  class="px-2 py-0.5 rounded bg-indigo-50 text-indigo-800 hover:bg-indigo-100 font-mono font-extrabold cursor-pointer"
                >
                  {{ row.payment_id_code }}
                </button>
                <span v-else class="text-gray-400">-</span>
              </td>
              <td class="px-2.5 py-2 font-semibold text-gray-800">{{ row.pic_name || '-' }}</td>
              <td class="px-2.5 py-2 font-mono text-gray-600">{{ row.transaction_date ? String(row.transaction_date).slice(0, 10) : '-' }}</td>
              <td class="px-2.5 py-2 font-mono font-bold text-[#0067AC]">{{ row.cls_code || '-' }}</td>
              <td class="px-2.5 py-2 font-mono text-gray-700">{{ row.program_code || '-' }}</td>
              <td class="px-2.5 py-2 max-w-[200px] truncate font-medium text-gray-800" :title="row.program_name">{{ row.program_name || '-' }}</td>
              <td class="px-2.5 py-2 bg-amber-50/60 font-bold text-gray-900">{{ row.category }}</td>
              <td class="px-2.5 py-2 text-right font-mono font-bold text-gray-900">{{ formatRupiah(row.amount) }}</td>
              <td class="px-2.5 py-2 font-mono text-gray-700">{{ row.nik_or_acc_no || 'xxxx' }}</td>
              <td class="px-2.5 py-2 font-semibold text-gray-900">{{ row.acc_name || '-' }}</td>
              <td class="px-2.5 py-2 max-w-[160px] truncate text-gray-500" :title="row.remarks">{{ row.remarks || '-' }}</td>
              <td class="px-2.5 py-2 text-right font-mono text-gray-700">{{ formatRupiah(row.dpp_amount) }}</td>
              <td class="px-2.5 py-2 text-right font-mono text-gray-700">{{ formatRupiah(row.ppn_amount) }}</td>
              <td class="px-2.5 py-2 text-right font-mono text-gray-700">{{ formatRupiah(row.pph_amount) }}</td>
              <td class="px-2.5 py-2 text-right font-mono font-extrabold text-[#002855]">{{ formatRupiah(row.total_transfer) }}</td>
              <td class="px-2.5 py-2 font-mono font-bold text-gray-700">{{ row.payment_code || '-' }}</td>
              <td
                class="px-2.5 py-2 font-mono text-[10px]"
                :class="row.duplicate_count > 1 ? 'bg-rose-100 text-rose-800 font-extrabold' : 'text-gray-500'"
                :title="row.duplicate_count > 1 ? $l('Potential Duplicate Check Key!', 'Potensi Double Payment!') : ''"
              >
                <span v-if="row.duplicate_count > 1" class="inline-flex items-center gap-1">
                  <AlertTriangle class="w-3 h-3 text-rose-600 shrink-0" />
                  <span>{{ row.check_key }}</span>
                </span>
                <span v-else>{{ row.check_key || '-' }}</span>
              </td>
              <td class="px-2.5 py-2 text-center">
                <span class="px-2 py-0.5 rounded-full border text-[10px] font-bold" :class="statusBadgeClass(row.validation_status)">
                  {{ statusLabel(row.validation_status) }}
                </span>
              </td>
              <td class="px-2.5 py-2 text-center">
                <div class="inline-flex items-center gap-1">
                  <button
                    v-if="row.validation_status !== 'APPROVED_FINAL'"
                    type="button"
                    @click="openEditModal(row)"
                    class="p-1.5 rounded-lg bg-gray-100 hover:bg-gray-200 text-gray-700 cursor-pointer"
                    :title="$l('Edit Tax / Acc / Payment Code', 'Edit Pajak / Rekening / Payment Code')"
                  >
                    <Edit3 class="w-3.5 h-3.5" />
                  </button>
                  <button
                    v-if="canApproveL1 && (row.validation_status === 'PENDING_LND' || row.validation_status === 'REJECTED')"
                    type="button"
                    @click="validateSingle(row, 'APPROVE')"
                    class="px-2 py-1 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white font-bold text-[10px] cursor-pointer"
                  >
                    App 1
                  </button>
                  <button
                    v-if="canApproveL1 && (row.validation_status === 'PENDING_LND' || row.validation_status === 'APPROVED_1')"
                    type="button"
                    @click="validateSingle(row, 'REJECT')"
                    class="px-2 py-1 rounded-lg bg-rose-50 hover:bg-rose-100 text-rose-700 font-bold text-[10px] cursor-pointer"
                  >
                    Reject
                  </button>
                </div>
              </td>
            </tr>
            <tr v-if="!loading && details.length === 0">
              <td colspan="21" class="px-4 py-10 text-center text-xs text-gray-400">
                {{ $l('No payment detail lines found. Submit a payment in Create Payment or Import CF Excel.', 'Belum ada data rincian pembayaran. Buat di Create Payment atau Import Excel CF.') }}
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <!-- Edit Row Modal -->
    <div v-if="showEditModal && editForm" class="fixed inset-0 z-50 flex items-center justify-center p-4">
      <div class="fixed inset-0 bg-slate-950/70 backdrop-blur-xs" @click="showEditModal = false"></div>
      <div class="relative bg-white rounded-3xl max-w-xl w-full p-6 shadow-2xl border border-gray-100 z-10 space-y-4 text-xs">
        <div class="flex items-center justify-between border-b border-gray-100 pb-3">
          <div>
            <h3 class="text-sm font-extrabold text-gray-900">{{ $l(`Edit Payment Detail #${editForm.detail_number}`, `Edit Rincian Pembayaran #${editForm.detail_number}`) }}</h3>
            <p class="text-[11px] text-gray-500">{{ editForm.cls_code }} &bull; {{ editForm.category }}</p>
          </div>
          <button type="button" @click="showEditModal = false" class="p-1.5 rounded-full hover:bg-gray-100 cursor-pointer"><X class="w-4 h-4" /></button>
        </div>

        <div class="grid grid-cols-2 gap-3">
          <div>
            <label class="block font-bold text-gray-700 mb-1">NIK / Account Number</label>
            <input v-model="editForm.nik_or_acc_no" type="text" class="w-full bg-gray-50 rounded-xl px-3 py-2 border border-gray-200 font-mono" />
          </div>
          <div>
            <label class="block font-bold text-gray-700 mb-1">Account Name</label>
            <input v-model="editForm.acc_name" type="text" class="w-full bg-gray-50 rounded-xl px-3 py-2 border border-gray-200" />
          </div>
          <div>
            <label class="block font-bold text-gray-700 mb-1">Payment Code (e.g. RS132)</label>
            <input v-model="editForm.payment_code" type="text" placeholder="RS132" class="w-full bg-gray-50 rounded-xl px-3 py-2 border border-gray-200 font-mono font-bold" />
          </div>
          <div>
            <label class="block font-bold text-gray-700 mb-1">Invoice Number</label>
            <input v-model="editForm.invoice_number" type="text" class="w-full bg-gray-50 rounded-xl px-3 py-2 border border-gray-200 font-mono" />
          </div>
          <div>
            <label class="block font-bold text-gray-700 mb-1">Harga Dasar (DPP)</label>
            <AppNumberInput :model-value="editForm.dpp_amount" @update:model-value="editForm.dpp_amount = Number($event || 0); recalcEditTransfer()" class="w-full bg-white rounded-xl px-3 py-2 border border-gray-300 font-mono font-bold" />
          </div>
          <div>
            <label class="block font-bold text-gray-700 mb-1">PPN (+)</label>
            <AppNumberInput :model-value="editForm.ppn_amount" @update:model-value="editForm.ppn_amount = Number($event || 0); recalcEditTransfer()" class="w-full bg-white rounded-xl px-3 py-2 border border-gray-300 font-mono font-bold" />
          </div>
          <div>
            <label class="block font-bold text-gray-700 mb-1">PPh (-)</label>
            <AppNumberInput :model-value="editForm.pph_amount" @update:model-value="editForm.pph_amount = Number($event || 0); recalcEditTransfer()" class="w-full bg-white rounded-xl px-3 py-2 border border-gray-300 font-mono font-bold" />
          </div>
          <div>
            <label class="block font-bold text-[#0067AC] mb-1">Total Transfer</label>
            <div class="w-full bg-[#EBF4FC] rounded-xl px-3 py-2 border border-blue-200 font-mono font-extrabold text-[#002855]">
              {{ formatRupiah(editForm.total_transfer) }}
            </div>
          </div>
          <div class="col-span-2">
            <label class="block font-bold text-gray-700 mb-1">Remarks</label>
            <input v-model="editForm.remarks" type="text" class="w-full bg-gray-50 rounded-xl px-3 py-2 border border-gray-200" />
          </div>
        </div>

        <div class="flex justify-end gap-2 pt-3 border-t border-gray-100">
          <button type="button" @click="showEditModal = false" class="px-4 py-2 rounded-full bg-gray-100 font-bold text-gray-700 cursor-pointer">{{ $l('Cancel', 'Batal') }}</button>
          <button type="button" @click="saveEditModal" :disabled="processing" class="px-5 py-2 rounded-full bg-[#0067AC] text-white font-bold cursor-pointer">
            {{ $l('Save Changes', 'Simpan Perubahan') }}
          </button>
        </div>
      </div>
    </div>

    <!-- Generate Payment Form Modal -->
    <div v-if="showCreatePfModal" class="fixed inset-0 z-50 flex items-center justify-center p-4">
      <div class="fixed inset-0 bg-slate-950/70 backdrop-blur-xs" @click="showCreatePfModal = false"></div>
      <div class="relative bg-white rounded-3xl max-w-lg w-full p-6 shadow-2xl border border-gray-100 z-10 space-y-4 text-xs">
        <div class="flex items-start gap-3">
          <div class="w-10 h-10 rounded-2xl bg-blue-50 text-[#0067AC] flex items-center justify-center shrink-0">
            <ShieldCheck class="w-5 h-5" />
          </div>
          <div>
            <h3 class="text-sm font-extrabold text-gray-900">{{ $l('Create Payment Realization', 'Buat Realisasi Pembayaran untuk Persetujuan Final') }}</h3>
            <p class="text-[11px] text-gray-500 mt-0.5">{{ $l(`Combining ${selectedApproved1Count} L&D-validated items totaling ${formatRupiah(selectedApproved1Sum)}.`, `Menggabungkan ${selectedApproved1Count} item tervalidasi L&D senilai ${formatRupiah(selectedApproved1Sum)}.`) }}</p>
          </div>
        </div>

        <div class="space-y-3">
          <div>
            <label class="block font-bold text-gray-700 mb-1">Form Date</label>
            <input v-model="pfForm.form_date" type="date" class="w-full bg-gray-50 rounded-xl px-3 py-2 border border-gray-200 font-mono" />
          </div>
          <div>
            <label class="block font-bold text-gray-700 mb-1">{{ $l('Form Title (Optional)', 'Judul Form (Opsional)') }}</label>
            <input v-model="pfForm.title" type="text" placeholder="Auto-generated PF26xxx — Learning & Development Division" class="w-full bg-gray-50 rounded-xl px-3 py-2 border border-gray-200" />
          </div>
          <div>
            <label class="block font-bold text-gray-700 mb-1">Notes</label>
            <textarea v-model="pfForm.notes" rows="2" class="w-full bg-gray-50 rounded-xl px-3 py-2 border border-gray-200"></textarea>
          </div>
          <label class="flex items-center gap-2 font-bold text-gray-800 cursor-pointer">
            <input type="checkbox" v-model="pfForm.submit_for_final" class="rounded text-[#0067AC]" />
            <span>{{ $l('Submit immediately to Kadiv Final Approval', 'Langsung ajukan ke Final Approval Kadiv') }}</span>
          </label>
        </div>

        <div class="flex justify-end gap-2 pt-3 border-t border-gray-100">
          <button type="button" @click="showCreatePfModal = false" class="px-4 py-2 rounded-full bg-gray-100 font-bold text-gray-700 cursor-pointer">{{ $l('Cancel', 'Batal') }}</button>
          <button type="button" @click="submitCreatePaymentForm" :disabled="processing" class="px-5 py-2 rounded-full bg-[#002855] text-white font-extrabold cursor-pointer">
            {{ $l('Create Payment Realization', 'Buat Realisasi Pembayaran') }}
          </button>
        </div>
      </div>
    </div>

    <!-- Import Preview Modal -->
    <div v-if="showImportModal && importPreview" class="fixed inset-0 z-50 flex items-center justify-center p-4">
      <div class="fixed inset-0 bg-slate-950/70 backdrop-blur-xs" @click="showImportModal = false"></div>
      <div class="relative bg-white rounded-3xl max-w-4xl w-full p-6 shadow-2xl border border-gray-100 z-10 space-y-4 text-xs max-h-[85vh] flex flex-col">
        <div class="flex items-center justify-between border-b border-gray-100 pb-3">
          <div>
            <h3 class="text-sm font-extrabold text-gray-900">{{ $l('Import Excel Payment Details Preview', 'Pratinjau Impor Excel Detail Pembayaran') }}</h3>
            <p class="text-[11px] text-gray-500">
              {{ importPreview.summary?.valid_rows }} rows • Total: {{ formatRupiah(importPreview.summary?.total_transfer) }}
              <span v-if="importPreview.summary?.duplicate_warnings > 0" class="text-rose-600 font-bold ml-2">
                ({{ importPreview.summary.duplicate_warnings }} potential duplicate Check Keys!)
              </span>
            </p>
          </div>
          <button type="button" @click="showImportModal = false" class="p-1.5 rounded-full hover:bg-gray-100 cursor-pointer"><X class="w-4 h-4" /></button>
        </div>

        <div class="overflow-auto flex-1 border border-gray-200 rounded-2xl">
          <table class="w-full text-[11px] whitespace-nowrap">
            <thead class="bg-gray-100 font-bold text-gray-700 sticky top-0">
              <tr>
                <th class="px-2.5 py-2 text-left">CLS ID</th>
                <th class="px-2.5 py-2 text-left">Program</th>
                <th class="px-2.5 py-2 text-left">Category</th>
                <th class="px-2.5 py-2 text-left">NIK/Acc No</th>
                <th class="px-2.5 py-2 text-left">Acc Name</th>
                <th class="px-2.5 py-2 text-right">Transfer</th>
                <th class="px-2.5 py-2 text-left">Check</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
              <tr v-for="(r, idx) in importPreview.rows_preview" :key="idx" :class="r.is_duplicate_warning ? 'bg-rose-50' : ''">
                <td class="px-2.5 py-1.5 font-mono font-bold">{{ r.cls_code }}</td>
                <td class="px-2.5 py-1.5">{{ r.program_code }}</td>
                <td class="px-2.5 py-1.5 font-bold">{{ r.category }}</td>
                <td class="px-2.5 py-1.5 font-mono">{{ r.nik_or_acc_no }}</td>
                <td class="px-2.5 py-1.5">{{ r.acc_name }}</td>
                <td class="px-2.5 py-1.5 text-right font-mono font-bold">{{ formatRupiah(r.total_transfer) }}</td>
                <td class="px-2.5 py-1.5 font-mono text-[10px]" :class="r.is_duplicate_warning ? 'text-rose-700 font-bold' : 'text-gray-500'">
                  {{ r.check_key }} {{ r.is_duplicate_warning ? '(! DOUBLE)' : '' }}
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <div class="flex justify-end gap-2 pt-3 border-t border-gray-100">
          <button type="button" @click="showImportModal = false" class="px-4 py-2 rounded-full bg-gray-100 font-bold text-gray-700 cursor-pointer">{{ $l('Cancel', 'Batal') }}</button>
          <button type="button" @click="commitImportExcel" :disabled="importLoading" class="px-5 py-2 rounded-full bg-[#0067AC] text-white font-extrabold cursor-pointer">
            {{ importLoading ? $l('Importing...', 'Mengimpor...') : $l('Commit Import to Payment Details', 'Simpan Impor ke Detail Pembayaran') }}
          </button>
        </div>
      </div>
    </div>
  </div>
</template>
