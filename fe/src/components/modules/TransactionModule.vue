<script setup>
import { computed, ref } from 'vue'
import {
  Receipt,
  Plus,
  Scale,
  CheckCircle,
  Clock,
  Wallet,
  FileCheck,
  Download,
  XCircle,
  Layers,
  Users,
  Eye,
  Edit3
} from 'lucide-vue-next'
import DataTable from '@/components/DataTable.vue'
import TransactionCreatePage from './transactions/TransactionCreatePage.vue'
import TransactionDetailPage from './transactions/TransactionDetailPage.vue'
import TransactionMonitoringModule from './transactions/TransactionMonitoringModule.vue'
import PaymentDetailsModule from './transactions/PaymentDetailsModule.vue'
import PaymentFormsModule from './transactions/PaymentFormsModule.vue'
import apiClient from '@/api/client'
import { useAuthStore } from '@/stores/auth'
import { useI18n } from '@/i18n'

const { l } = useI18n()
const auth = useAuthStore()

const props = defineProps({
  financials: {
    type: Array,
    default: () => []
  },
  flowSteps: {
    type: Array,
    default: () => []
  },
  viewMode: {
    type: String,
    default: 'list'
  },
  selectedTransactionId: {
    type: [Number, String],
    default: undefined
  },
  isCheckerRole: {
    type: Boolean,
    default: false
  },
  canCreateVoucher: {
    type: Boolean,
    default: true
  }
})

const emit = defineEmits([
  'approve-voucher',
  'refresh-list',
  'update:viewMode',
  'update:selectedTransactionId'
])

const internalViewMode = ref('list')
const transactionViewMode = computed({
  get: () => props.viewMode !== undefined && props.viewMode !== null ? props.viewMode : internalViewMode.value,
  set: (val) => {
    internalViewMode.value = val
    emit('update:viewMode', val)
  }
})

const internalTransactionId = ref(null)
const activeTransactionId = computed({
  get: () => props.selectedTransactionId !== undefined ? props.selectedTransactionId : internalTransactionId.value,
  set: (val) => {
    internalTransactionId.value = val
    emit('update:selectedTransactionId', val)
  }
})

const postCreateSuccessMessage = ref('')
const downloadingId = ref(null)
const selectedProgramFilter = ref('ALL')
const selectedStatusFilter = ref('ALL')

function openCreate() {
  activeTransactionId.value = null
  postCreateSuccessMessage.value = ''
  transactionViewMode.value = 'create'
}

function openDetail(id) {
  postCreateSuccessMessage.value = ''
  activeTransactionId.value = Number(id)
  transactionViewMode.value = 'detail'
}

function openEdit(id) {
  postCreateSuccessMessage.value = ''
  activeTransactionId.value = Number(id)
  transactionViewMode.value = 'edit'
}

function handleTransactionCreated(payload) {
  postCreateSuccessMessage.value = payload?.message || l(
    'Disposition sent! Payment lines are now in Payment Details for approval.',
    'Disposisi terkirim! Rincian pembayaran kini masuk ke Detail Pembayaran untuk proses persetujuan.'
  )
  emit('refresh-list')
  activeTransactionId.value = null
  transactionViewMode.value = 'payment_details'
}

function handleSavedDraft(payload) {
  postCreateSuccessMessage.value = payload?.message || l('Draft saved.', 'Draft berhasil disimpan.')
  emit('refresh-list')
  if (payload?.transaction?.id) {
    activeTransactionId.value = Number(payload.transaction.id)
    transactionViewMode.value = 'edit'
  } else {
    transactionViewMode.value = 'list'
  }
}

function canEditRow(row) {
  if (!row || ['APPROVED', 'REJECTED'].includes(row.status)) return false
  const role = auth.user?.role_name
  const isSuper = role === 'Super Admin' || Boolean(auth.user?.level?.is_admin)
  const isMaker = auth.user && Number(row.maker_id) === Number(auth.user.id)
  return Boolean(isSuper || isMaker || ['DRAFT', 'REVISED'].includes(row.status))
}

async function downloadReceipt(row, lineIdx = null, fileName = null) {
  if (!row.receipt_file_path && lineIdx === null) return
  downloadingId.value = `${row.id}_${lineIdx ?? 'main'}`
  try {
    const response = await apiClient.get(`/transactions/${row.id}/receipt`, {
      params: lineIdx !== null ? { line_index: lineIdx } : {},
      responseType: 'blob'
    })
    const blob = new Blob([response.data], { type: response.headers['content-type'] || 'application/octet-stream' })
    const url = window.URL.createObjectURL(blob)
    const link = document.createElement('a')
    link.href = url
    link.setAttribute('download', fileName || row.receipt_file_name || `${row.trx_number}_receipt`)
    document.body.appendChild(link)
    link.click()
    link.parentNode.removeChild(link)
    window.URL.revokeObjectURL(url)
  } finally {
    downloadingId.value = null
  }
}

function canApproveRow(row) {
  if (!row || !['PENDING_APPROVAL', 'REVISED'].includes(row.status)) return false
  if (auth.user && Number(row.maker_id) === Number(auth.user.id)) return false
  const role = auth.user?.role_name
  if (role === 'Super Admin' || auth.user?.level?.is_admin) return true
  if (props.flowSteps && props.flowSteps.length > 0) {
    const activeStep = props.flowSteps.find(s => Number(s.step_order) === Number(row.current_step_order || 1))
    return Boolean(activeStep && activeStep.role_name === role)
  }
  return props.isCheckerRole
}

function formatRupiah(num) {
  if (num === null || num === undefined) return 'Rp 0'
  return new Intl.NumberFormat('id-ID', {
    style: 'currency',
    currency: 'IDR',
    maximumFractionDigits: 0
  }).format(num)
}

function formatVarianceRupiah(variance) {
  const val = Number(variance || 0)
  if (val < 0) {
    return `(${formatRupiah(Math.abs(val))})`
  }
  return formatRupiah(val)
}

function lineVariance(cl) {
  if (cl?.remaining_after !== undefined && cl?.remaining_after !== null) {
    return Number(cl.remaining_after)
  }
  const base = Number(cl?.base_budget || 0)
  const cumulative = Number(cl?.already_claimed_before || 0) + Number(cl?.claim_amount || 0)
  return base - cumulative
}

function getRowBudgetMetrics(row) {
  if (Array.isArray(row?.claim_lines) && row.claim_lines.length > 0) {
    const byKey = {}
    row.claim_lines.forEach((cl) => {
      const groupKey = row.claim_scope === 'EMPLOYEE'
        ? `${cl.class_enrollment_id || row.class_enrollment_id || 'emp'}::${cl.budget_key}`
        : cl.budget_key
      if (!byKey[groupKey]) {
        byKey[groupKey] = {
          base: Number(cl.base_budget || 0),
          initialBefore: Number(cl.already_claimed_before || 0),
          claimedInTrx: 0
        }
      }
      byKey[groupKey].claimedInTrx += Number(cl.claim_amount || 0)
    })
    const entries = Object.values(byKey)
    const pagu = entries.reduce((s, g) => s + g.base, 0)
    const realizedCumulative = entries.reduce((s, g) => s + g.initialBefore + g.claimedInTrx, 0)
    return { pagu, realizedCumulative, variance: pagu - realizedCumulative }
  }
  const prog = row?.training_program || row?.training_class?.program
  if (prog && Number(prog.total_budget || 0) > 0) {
    const pagu = Number(prog.total_budget || 0)
    const realizedCumulative = Number(prog.realization_amount || row.amount || 0)
    return { pagu, realizedCumulative, variance: pagu - realizedCumulative }
  }
  return { pagu: null, realizedCumulative: Number(row?.amount || 0), variance: null }
}

function rowParticipantLabel(row) {
  const names = [...new Set((row?.claim_lines || []).map(cl => cl.participant_name).filter(Boolean))]
  if (names.length > 1) {
    const preview = names.slice(0, 2).join(', ') + (names.length > 2 ? ', ...' : '')
    return `${names.length} ${l('Employees', 'Karyawan')} (${preview})`
  }
  if (names.length === 1) return names[0]
  return row?.enrollment?.participant_name || '-'
}

const totalDisbursed = computed(() => {
  return props.financials
    .filter(f => f.status === 'APPROVED')
    .reduce((sum, f) => sum + Number(f.amount || 0), 0)
})

const pendingDisbursed = computed(() => {
  return props.financials
    .filter(f => f.status === 'PENDING_APPROVAL')
    .reduce((sum, f) => sum + Number(f.amount || 0), 0)
})

const enrichedFinancials = computed(() =>
  (props.financials || []).map((f) => {
    const prog = f.training_program || f.training_class?.program
    return {
      ...f,
      resolved_program_id: prog?.id || f.training_program_id || f.training_class?.program_id || null,
      program_code_display: prog?.program_code || '',
      program_display: prog?.title || '-'
    }
  })
)

const programFilterOptions = computed(() => {
  const map = new Map()
  enrichedFinancials.value.forEach((f) => {
    const pid = f.resolved_program_id
    if (!pid) return
    if (!map.has(String(pid))) {
      map.set(String(pid), {
        id: String(pid),
        code: f.program_code_display || `PRG-${pid}`,
        title: f.program_display || '-',
        program: f.training_program || f.training_class?.program || null,
        count: 0
      })
    }
    map.get(String(pid)).count += 1
  })
  return Array.from(map.values()).sort((a, b) => a.code.localeCompare(b.code))
})

const filteredFinancials = computed(() => {
  return enrichedFinancials.value.filter((f) => {
    if (selectedProgramFilter.value !== 'ALL' && String(f.resolved_program_id || '') !== String(selectedProgramFilter.value)) {
      return false
    }
    if (selectedStatusFilter.value !== 'ALL' && f.status !== selectedStatusFilter.value) {
      return false
    }
    return true
  })
})

const selectedProgramSummary = computed(() => {
  if (selectedProgramFilter.value === 'ALL') return null
  const matchOpt = programFilterOptions.value.find(o => o.id === String(selectedProgramFilter.value))
  const rows = enrichedFinancials.value.filter(f => String(f.resolved_program_id || '') === String(selectedProgramFilter.value))
  const approvedAmt = rows.filter(r => ['APPROVED', 'DISBURSED'].includes(r.status)).reduce((s, r) => s + Number(r.amount || 0), 0)
  const pendingAmt = rows.filter(r => ['PENDING_APPROVAL', 'REVISED'].includes(r.status)).reduce((s, r) => s + Number(r.amount || 0), 0)
  const draftAmt = rows.filter(r => r.status === 'DRAFT').reduce((s, r) => s + Number(r.amount || 0), 0)
  const totalBudget = Number(matchOpt?.program?.total_budget || 0)
  return {
    code: matchOpt?.code || '',
    title: matchOpt?.title || '-',
    count: rows.length,
    totalBudget,
    approvedAmt,
    pendingAmt,
    draftAmt,
    variance: totalBudget > 0 ? totalBudget - approvedAmt - pendingAmt : null
  }
})

const transactionColumns = computed(() => [
  { key: 'trx_number', label: l('Payment / Claim No.', 'No. Pembayaran / Klaim'), sortable: true },
  { key: 'program_display', label: l('Program Name', 'Nama Program'), sortable: true },
  { key: 'description', label: l('Transaction Details & Purpose', 'Rincian Transaksi & Keperluan'), sortable: true },
  { key: 'category', label: l('Cost Category', 'Kategori Biaya'), sortable: true },
  {
    key: 'budget_ceiling',
    label: l('Budget Ceiling (Pagu)', 'Pagu Budget'),
    sortable: false,
    align: 'right'
  },
  {
    key: 'amount',
    label: l('Payment / Claim (IDR)', 'Nominal Klaim (IDR)'),
    sortable: true,
    align: 'right',
    format: (val) => formatRupiah(val)
  },
  {
    key: 'budget_variance',
    label: l('Balance / Over-Budget', 'Sisa / Selisih Pagu'),
    sortable: false,
    align: 'right'
  },
  { key: 'maker.name', label: l('Requester (Maker)', 'Pengaju Transaksi'), sortable: true },
  { key: 'status', label: l('Checker Authorization', 'Status Verifikasi'), sortable: true, align: 'center' },
  {
    key: 'created_at',
    label: l('Transaction Date', 'Tgl Transaksi'),
    sortable: true,
    format: (val) => val ? val.substring(0, 10) : '-'
  }
])
</script>

<template>
  <!-- Sub-View 0: Monitoring Transactions (Pie Chart & Bar Chart) -->
  <TransactionMonitoringModule
    v-if="transactionViewMode === 'monitoring'"
    @open-create-payment="openCreate"
    @open-list="activeTransactionId = null; transactionViewMode = 'list'"
    @open-payment-details="activeTransactionId = null; transactionViewMode = 'payment_details'"
    @open-payment-forms="activeTransactionId = null; transactionViewMode = 'payment_forms'"
    @open-payment-form-detail="(pfId) => { activeTransactionId = Number(pfId); transactionViewMode = 'payment_form_detail' }"
  />

  <!-- Sub-View 1: Full-Page Multi-Termin Payment & Claim Form (Create / Edit) -->
  <TransactionCreatePage
    v-else-if="transactionViewMode === 'create' || transactionViewMode === 'edit'"
    :key="transactionViewMode === 'edit' ? `edit-trx-${activeTransactionId || 'new'}` : 'create-trx'"
    :edit-transaction-id="transactionViewMode === 'edit' ? activeTransactionId : null"
    :initial-success-message="transactionViewMode === 'edit' ? postCreateSuccessMessage : ''"
    @back="postCreateSuccessMessage = ''; activeTransactionId = null; transactionViewMode = 'list'"
    @created="handleTransactionCreated"
    @saved-draft="handleSavedDraft"
    @open-edit="openEdit"
  />

  <!-- Sub-View 2: Transaction Detail & Multi-Approval Workflow -->
  <TransactionDetailPage
    v-else-if="transactionViewMode === 'detail' && activeTransactionId"
    :transaction-id="activeTransactionId"
    :initial-success-message="postCreateSuccessMessage"
    @back="postCreateSuccessMessage = ''; activeTransactionId = null; transactionViewMode = 'list'"
    @edit="openEdit"
    @open-payment-details="(msg) => { postCreateSuccessMessage = msg || ''; activeTransactionId = null; transactionViewMode = 'payment_details' }"
    @refresh-list="emit('refresh-list')"
  />

  <!-- Sub-View 2B: Granular Payment Details (CF - L&D Approval 1) -->
  <PaymentDetailsModule
    v-else-if="transactionViewMode === 'payment_details'"
    :initial-success-message="postCreateSuccessMessage"
    @back="postCreateSuccessMessage = ''; activeTransactionId = null; transactionViewMode = 'list'"
    @open-create-payment="openCreate"
    @open-payment-form="(pfId) => { postCreateSuccessMessage = ''; activeTransactionId = Number(pfId); transactionViewMode = 'payment_form_detail' }"
    @refresh-list="emit('refresh-list')"
  />

  <!-- Sub-View 2C: Consolidated Payment Forms (PF - Kadiv Final Approval) -->
  <PaymentFormsModule
    v-else-if="transactionViewMode === 'payment_forms' || transactionViewMode === 'payment_form_detail'"
    :initial-form-id="transactionViewMode === 'payment_form_detail' ? activeTransactionId : null"
    @back="activeTransactionId = null; transactionViewMode = 'list'"
    @open-payment-details="activeTransactionId = null; transactionViewMode = 'payment_details'"
    @update:selected-form-id="(pfId) => { activeTransactionId = pfId ? Number(pfId) : null; transactionViewMode = pfId ? 'payment_form_detail' : 'payment_forms' }"
    @refresh-list="emit('refresh-list')"
  />

  <!-- Sub-View 3: Main Financial Transactions Ledger -->
  <div v-else class="flex flex-col gap-5">
    
    <!-- Top Summary Statistics Cards (Standard BWS Strip) -->
    <div class="grid grid-cols-2 md:grid-cols-4 gap-4">
      <div class="bg-white rounded-2xl p-4 shadow-sm border border-gray-100 flex items-center gap-3">
        <div class="w-10 h-10 rounded-xl bg-emerald-50 text-emerald-700 flex items-center justify-center font-bold">
          <CheckCircle class="w-5 h-5" />
        </div>
        <div>
          <p class="text-[11px] text-gray-400 font-medium">{{ $l('Disbursed Realization', 'Realisasi Terbayar') }}</p>
          <p class="text-xl font-extrabold text-[#0067AC] font-mono">{{ formatRupiah(totalDisbursed) }}</p>
        </div>
      </div>

      <div class="bg-white rounded-2xl p-4 shadow-sm border border-gray-100 flex items-center gap-3">
        <div class="w-10 h-10 rounded-xl bg-amber-50 text-amber-700 flex items-center justify-center font-bold">
          <Scale class="w-5 h-5" />
        </div>
        <div>
          <p class="text-[11px] text-gray-400 font-medium">{{ $l('Checker Queue', 'Antrean Verifikasi') }}</p>
          <p class="text-xl font-extrabold text-amber-600 font-mono">{{ formatRupiah(pendingDisbursed) }}</p>
        </div>
      </div>

      <div class="bg-white rounded-2xl p-4 shadow-sm border border-gray-100 flex items-center gap-3">
        <div class="w-10 h-10 rounded-xl bg-blue-50 text-[#0067AC] flex items-center justify-center font-bold">
          <Receipt class="w-5 h-5" />
        </div>
        <div>
          <p class="text-[11px] text-gray-400 font-medium">{{ $l('Total Payments & Claims', 'Total Pembayaran & Klaim') }}</p>
          <p class="text-xl font-extrabold text-gray-900">{{ financials.length }} {{ $l(financials.length === 1 ? 'Document' : 'Documents', 'Dokumen') }}</p>
        </div>
      </div>

      <div class="bg-white rounded-2xl p-4 shadow-sm border border-gray-100 flex items-center gap-3">
        <div class="w-10 h-10 rounded-xl bg-purple-50 text-purple-700 flex items-center justify-center font-bold">
          <FileCheck class="w-5 h-5" />
        </div>
        <div>
          <p class="text-[11px] text-gray-400 font-medium">{{ $l('Four-Eyes Control', 'Kontrol Ganda') }}</p>
          <p class="text-xl font-extrabold text-purple-700">{{ $l('100% Verified', '100% Sah') }}</p>
        </div>
      </div>
    </div>

    <!-- Selected Program Summary Strip (when filtered to 1 program) -->
    <div
      v-if="selectedProgramSummary"
      class="bg-[#EBF4FC]/70 border border-blue-200 rounded-2xl p-4 flex flex-wrap items-center justify-between gap-4 text-xs"
    >
      <div>
        <div class="flex items-center gap-2">
          <span class="font-mono font-extrabold text-[11px] px-2 py-0.5 rounded-full bg-white text-[#0067AC] border border-blue-200">
            {{ selectedProgramSummary.code }}
          </span>
          <span class="font-extrabold text-[#002855] text-sm">{{ selectedProgramSummary.title }}</span>
        </div>
        <p class="text-[11px] text-[#0067AC] mt-0.5">
          {{ selectedProgramSummary.count }} {{ $l('Transaction Documents', 'Dokumen Transaksi') }}
          <span v-if="selectedProgramSummary.totalBudget > 0">
            &bull; {{ $l('Total Program RAB:', 'Total Pagu Program:') }}
            <strong class="font-mono">{{ formatRupiah(selectedProgramSummary.totalBudget) }}</strong>
          </span>
        </p>
      </div>

      <div class="flex flex-wrap items-center gap-5 font-mono">
        <div>
          <span class="block text-[10px] font-sans font-bold uppercase text-emerald-700">{{ $l('Approved', 'Disetujui') }}</span>
          <strong class="text-sm text-emerald-800">{{ formatRupiah(selectedProgramSummary.approvedAmt) }}</strong>
        </div>
        <div>
          <span class="block text-[10px] font-sans font-bold uppercase text-amber-700">{{ $l('Pending', 'Menunggu') }}</span>
          <strong class="text-sm text-amber-700">{{ formatRupiah(selectedProgramSummary.pendingAmt) }}</strong>
        </div>
        <div v-if="selectedProgramSummary.draftAmt > 0">
          <span class="block text-[10px] font-sans font-bold uppercase text-gray-500">{{ $l('Draft', 'Draft') }}</span>
          <strong class="text-sm text-gray-700">{{ formatRupiah(selectedProgramSummary.draftAmt) }}</strong>
        </div>
        <div v-if="selectedProgramSummary.variance !== null">
          <span class="block text-[10px] font-sans font-bold uppercase text-[#002855]">{{ $l('Program Balance', 'Sisa / Selisih Program') }}</span>
          <strong class="text-sm" :class="selectedProgramSummary.variance < 0 ? 'text-rose-600' : 'text-[#002855]'">
            {{ formatVarianceRupiah(selectedProgramSummary.variance) }}
          </strong>
        </div>
      </div>
    </div>

    <!-- Financial Transactions Standard Table Component -->
    <DataTable
      :data="filteredFinancials"
      :columns="transactionColumns"
      date-key="created_at"
      export-filename="bws_training_budget_transactions"
      :default-per-page="10"
    >
      <template #filters>
        <!-- Filter by Program -->
        <select
          v-model="selectedProgramFilter"
          class="bg-white text-xs font-semibold text-gray-700 rounded-full px-3 py-2 border border-gray-200 focus:border-[#0067AC] focus:outline-none shadow-2xs max-w-[260px] cursor-pointer"
          :title="$l('Filter by Training Program', 'Filter berdasarkan Program Pelatihan')"
        >
          <option value="ALL">{{ $l('All Training Programs', 'Semua Program Pelatihan') }}</option>
          <option v-for="opt in programFilterOptions" :key="opt.id" :value="opt.id">
            {{ opt.code }} — {{ opt.title }} ({{ opt.count }})
          </option>
        </select>

        <!-- Filter by Approval Status -->
        <select
          v-model="selectedStatusFilter"
          class="bg-white text-xs font-semibold text-gray-700 rounded-full px-3 py-2 border border-gray-200 focus:border-[#0067AC] focus:outline-none shadow-2xs cursor-pointer"
          :title="$l('Filter by Status', 'Filter berdasarkan Status')"
        >
          <option value="ALL">{{ $l('All Statuses', 'Semua Status') }}</option>
          <option value="DRAFT">Draft</option>
          <option value="PENDING_APPROVAL">{{ $l('Pending Approval', 'Menunggu Persetujuan') }}</option>
          <option value="REVISED">{{ $l('Revised', 'Perlu Revisi') }}</option>
          <option value="APPROVED">{{ $l('Approved', 'Disetujui Final') }}</option>
          <option value="REJECTED">{{ $l('Rejected', 'Ditolak') }}</option>
        </select>
      </template>

      <!-- Custom Cell: Voucher Code -->
      <template #cell-trx_number="{ row }">
        <span class="font-mono text-xs font-bold text-[#0067AC] block">{{ row.trx_number }}</span>
        <button
          v-if="row.receipt_file_path"
          type="button"
          @click="downloadReceipt(row)"
          :disabled="downloadingId === row.id"
          class="inline-flex items-center gap-1 text-[10px] font-bold text-emerald-700 hover:text-emerald-900 mt-0.5 cursor-pointer"
        >
          <Download class="w-3 h-3" />
          <span class="truncate max-w-[140px]">{{ row.receipt_file_name || $l('Download Receipt', 'Unduh Bukti') }}</span>
        </button>
        <span v-else class="text-[10px] text-gray-400">
          {{ $l('Attachment:', 'Lampiran:') }} {{ row.receipt_attachment_url ? $l('Valid Receipt', 'Kwitansi Sah') : $l('None', 'Belum Ada') }}
        </span>
      </template>

      <!-- Custom Cell: Program Name -->
      <template #cell-program_display="{ row }">
        <div class="min-w-[180px]">
          <span
            v-if="row.program_code_display"
            class="inline-block font-mono font-bold text-[10px] px-2 py-0.5 rounded-full bg-blue-50 text-[#0067AC] border border-blue-100 mb-0.5"
          >
            {{ row.program_code_display }}
          </span>
          <p class="font-bold text-xs text-gray-900 leading-snug">{{ row.program_display }}</p>
          <p v-if="row.training_class" class="text-[10px] text-gray-500 mt-0.5">
            {{ row.training_class.class_code }} &bull; {{ row.training_class.batch_name }}
          </p>
        </div>
      </template>

      <!-- Custom Cell: Description (Compact Single-Line) -->
      <template #cell-description="{ row }">
        <div class="flex items-center gap-1.5 max-w-[340px] whitespace-nowrap overflow-hidden">
          <span
            v-if="row.claim_scope === 'BULKY'"
            class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded text-[9px] font-extrabold bg-indigo-50 text-indigo-700 border border-indigo-200 shrink-0"
          >
            {{ $l('VENDOR', 'VENDOR') }}
          </span>
          <span
            v-else-if="row.claim_scope === 'EMPLOYEE'"
            class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded text-[9px] font-extrabold bg-[#EBF4FC] text-[#0067AC] border border-blue-200 shrink-0"
          >
            {{ $l('EMPLOYEE', 'KARYAWAN') }}
          </span>
          <span class="font-bold text-xs text-gray-900 truncate" :title="row.description">{{ row.description }}</span>
          <span
            v-if="Array.isArray(row.claim_lines) && row.claim_lines.length > 0"
            class="px-1.5 py-0.5 rounded bg-gray-100 text-gray-600 font-mono font-bold text-[10px] shrink-0"
          >
            {{ row.claim_lines.length }} {{ row.claim_lines.length === 1 ? 'item' : 'items' }}
          </span>
        </div>
      </template>

      <!-- Custom Cell: Budget Ceiling (Pagu) -->
      <template #cell-budget_ceiling="{ row }">
        <span class="font-mono text-xs font-semibold text-gray-700">
          {{ getRowBudgetMetrics(row).pagu !== null ? formatRupiah(getRowBudgetMetrics(row).pagu) : '-' }}
        </span>
      </template>

      <!-- Custom Cell: Amount -->
      <template #cell-amount="{ row }">
        <div class="text-right font-mono">
          <span class="text-xs font-bold text-gray-900 block">{{ formatRupiah(row.amount) }}</span>
          <span
            v-if="getRowBudgetMetrics(row).variance !== null && getRowBudgetMetrics(row).variance < 0"
            class="text-[10px] font-bold text-rose-600 block"
          >
            Over Budget
          </span>
        </div>
      </template>

      <!-- Custom Cell: Budget Variance (Remaining / Over-Budget in red parens) -->
      <template #cell-budget_variance="{ row }">
        <div v-if="getRowBudgetMetrics(row).variance !== null" class="text-right font-mono">
          <span
            class="text-xs font-extrabold block"
            :class="getRowBudgetMetrics(row).variance < 0 ? 'text-rose-600' : 'text-emerald-700'"
          >
            {{ formatVarianceRupiah(getRowBudgetMetrics(row).variance) }}
          </span>
          <span
            v-if="getRowBudgetMetrics(row).variance < 0"
            class="text-[9px] font-bold text-rose-600 uppercase block"
          >
            Over Budget
          </span>
        </div>
        <span v-else class="text-xs text-gray-400 font-mono">-</span>
      </template>

      <!-- Custom Cell: Category -->
      <template #cell-category="{ row }">
        <span class="px-2.5 py-0.5 rounded-full text-[10px] font-bold bg-[#f4f6f5] text-gray-700">
          {{ row.category }}
        </span>
      </template>

      <!-- Custom Cell: Status -->
      <template #cell-status="{ row }">
        <div class="flex flex-col items-center gap-1">
          <span
            class="inline-flex items-center gap-1.5 text-xs font-semibold px-3 py-1 rounded-full whitespace-nowrap"
            :class="row.status === 'APPROVED' ? 'bg-emerald-50 text-emerald-700' : row.status === 'REJECTED' ? 'bg-rose-50 text-rose-700' : row.status === 'DRAFT' ? 'bg-gray-100 text-gray-700' : row.status === 'REVISED' ? 'bg-orange-50 text-orange-700' : 'bg-amber-50 text-amber-700'"
          >
            <span
              class="w-1.5 h-1.5 rounded-full shrink-0"
              :class="row.status === 'APPROVED' ? 'bg-emerald-500' : row.status === 'REJECTED' ? 'bg-rose-500' : row.status === 'DRAFT' ? 'bg-gray-400' : row.status === 'REVISED' ? 'bg-orange-500' : 'bg-amber-500'"
            ></span>
            {{ row.approval_status_badge || (row.status === 'APPROVED' ? $l('Final Approved', 'Disetujui Final') : row.status === 'REJECTED' ? $l('Rejected', 'Ditolak') : row.status === 'DRAFT' ? $l('Draft', 'Draft') : $l('Pending Approval', 'Menunggu Persetujuan')) }}
          </span>
          <span
            v-if="flowSteps.length > 0 && row.status === 'PENDING_APPROVAL'"
            class="text-[10px] font-mono text-gray-500 font-semibold"
          >
            {{ $l(`Stage ${row.current_step_order || 1}/${flowSteps.length}`, `Tahap ${row.current_step_order || 1}/${flowSteps.length}`) }}
          </span>
        </div>
      </template>

      <!-- Action Column Slot -->
      <template #action="{ row }">
        <div class="inline-flex items-center gap-1.5">
          <button
            type="button"
            @click="openDetail(row.id)"
            class="px-3 py-1.5 rounded-full bg-[#EBF4FC] hover:bg-[#d5e9f8] text-[#0067AC] font-bold text-xs transition inline-flex items-center gap-1 cursor-pointer"
            :title="$l('View termin details & Multi-Approval', 'Lihat rincian termin & Multi-Approval')"
          >
            <Eye class="w-3.5 h-3.5" />
            <span>{{ $l('Detail', 'Detail') }}</span>
          </button>
          <button
            v-if="canEditRow(row)"
            type="button"
            @click="openEdit(row.id)"
            class="px-3 py-1.5 rounded-full bg-white hover:bg-gray-50 text-gray-700 border border-gray-200 font-bold text-xs transition inline-flex items-center gap-1 cursor-pointer"
            :title="$l('Edit payment / claim', 'Ubah pembayaran / klaim')"
          >
            <Edit3 class="w-3.5 h-3.5" />
            <span>{{ $l('Edit', 'Ubah') }}</span>
          </button>
          <template v-if="canApproveRow(row)">
            <button
              @click="emit('approve-voucher', row, 'APPROVE')"
              class="px-3 py-1.5 rounded-full bg-amber-500 hover:bg-amber-600 text-slate-950 font-bold text-xs transition shadow-2xs cursor-pointer"
              :title="$l('Approve current Multi-Approval stage', 'Setujui tahap Multi-Approval ini')"
            >
              {{ $l('Approve', 'Setujui') }}
            </button>
            <button
              @click="emit('approve-voucher', row, 'REJECT')"
              class="p-1.5 rounded-full bg-rose-50 hover:bg-rose-100 text-rose-700 border border-rose-200 transition cursor-pointer"
              :title="$l('Reject transaction', 'Tolak transaksi')"
            >
              <XCircle class="w-3.5 h-3.5" />
            </button>
          </template>
        </div>
      </template>
    </DataTable>

  </div>
</template>

