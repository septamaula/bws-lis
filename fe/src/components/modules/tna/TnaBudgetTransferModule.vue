<script setup>
import { ref, computed, onMounted, watch } from 'vue'
import {
  ArrowRightLeft,
  ArrowRight,
  Wallet,
  CheckCircle2,
  AlertTriangle,
  History,
  ShieldCheck,
  TrendingDown,
  TrendingUp,
  Info,
  RefreshCw,
  ArrowLeft,
  Upload,
  FileText,
  X,
  XCircle
} from 'lucide-vue-next'
import apiClient from '@/api/client'
import { useAuthStore } from '@/stores/auth'
import { useI18n } from '@/i18n'
import AuditTrailPanel from '@/components/AuditTrailPanel.vue'
import { useConfirm } from '@/composables/useConfirm'

const { l, formatLocaleDate } = useI18n()
const auth = useAuthStore()
const canApproveTransfer = computed(() => auth.hasPermission('approvals/tna_budget_transfer') || auth.hasPermission('tna/approve'))
const { confirmAction } = useConfirm()

const props = defineProps({
  initialProposalId: {
    type: [Number, String],
    default: null
  }
})

const emit = defineEmits(['back', 'refresh-list'])

const loading = ref(true)
const submitting = ref(false)
const proposals = ref([])
const transfers = ref([])

const selectedProposalId = ref(null)
const sourceItemId = ref(null)
const destItemId = ref(null)
const transferAmount = ref(0)
const reason = ref('')
const approvalType = ref('DOCUMENT') // 'DOCUMENT' | 'WORKFLOW'
const memoFile = ref(null)
const memoInputRef = ref(null)

// Workflow approval modal state (for 'WORKFLOW' / without document)
const showWorkflowModal = ref(false)
const workflowTarget = ref(null)
const workflowDecision = ref('APPROVE')
const workflowNotes = ref('')
const processingWorkflow = ref(false)

const feedback = ref({ type: '', text: '' })

function formatRupiah(num) {
  if (num === null || num === undefined || Number.isNaN(Number(num))) return 'Rp 0'
  return new Intl.NumberFormat('id-ID', {
    style: 'currency',
    currency: 'IDR',
    maximumFractionDigits: 0
  }).format(Number(num))
}

function formatDateTime(dt) {
  if (!dt) return '-'
  return formatLocaleDate(dt, {
    day: '2-digit',
    month: 'short',
    year: 'numeric'
  })
}

async function fetchData() {
  loading.value = true
  try {
    const { data } = await apiClient.get('/tna/budget-transfers')
    proposals.value = data.proposals || []
    transfers.value = data.transfers || []

    // Auto-select eligible proposal (initialProposalId or first eligible)
    const eligible = eligibleProposals.value
    if (props.initialProposalId && eligible.some(p => Number(p.id) === Number(props.initialProposalId))) {
      selectedProposalId.value = Number(props.initialProposalId)
    } else if (!selectedProposalId.value || !eligible.some(p => Number(p.id) === Number(selectedProposalId.value))) {
      selectedProposalId.value = eligible[0]?.id || null
    }
  } catch (err) {
    feedback.value = {
      type: 'error',
      text: err.response?.data?.message || l('Failed to load TNA budget transfer data.', 'Gagal memuat data transfer anggaran TNA.')
    }
  } finally {
    loading.value = false
  }
}

onMounted(() => {
  fetchData()
})

const eligibleProposals = computed(() => {
  return proposals.value.filter(p => p.status === 'APPROVED' && p.tna_status === 'Aktif')
})

const selectedProposal = computed(() => {
  return eligibleProposals.value.find(p => Number(p.id) === Number(selectedProposalId.value)) || null
})

const proposalOptions = computed(() => {
  return eligibleProposals.value.map(p => ({
    value: p.id,
    label: `${p.proposal_code} — ${l('Fiscal Year', 'Tahun')} ${p.year} (${p.department})`,
    subLabel: `${l('Remaining Budget:', 'Sisa Anggaran:')} ${formatRupiah(p.remaining_budget)}`
  }))
})

const currentItems = computed(() => {
  if (!selectedProposal.value || !Array.isArray(selectedProposal.value.items)) return []
  return selectedProposal.value.items.map(it => {
    const budget = Number(it.budget ?? it.estimated_cost ?? 0)
    const real = Number(it.realization_amount ?? 0)
    const rem = Math.max(0, budget - real)
    return {
      ...it,
      _budget: budget,
      _realization: real,
      _remaining: rem,
      _name: it.recommended_program || it.sub_category_name || l('Training Program', 'Program Pelatihan'),
      _cat: it.category?.main_category ? `[${it.category.main_category}] ${it.category_name || it.category?.name}` : (it.category_name || it.category?.name || '-')
    }
  })
})

const sourceItemOptions = computed(() => {
  return currentItems.value.map(it => ({
    value: it.id,
    label: it._name,
    subLabel: `${it._cat} • ${l('Remaining:', 'Sisa:')} ${formatRupiah(it._remaining)}`
  }))
})

const destItemOptions = computed(() => {
  return currentItems.value
    .filter(it => Number(it.id) !== Number(sourceItemId.value))
    .map(it => ({
      value: it.id,
      label: it._name,
      subLabel: `${it._cat} • ${l('Current Budget:', 'Pagu Eksisting:')} ${formatRupiah(it._budget)}`
    }))
})

const sourceItem = computed(() => {
  return currentItems.value.find(it => Number(it.id) === Number(sourceItemId.value)) || null
})

const destItem = computed(() => {
  return currentItems.value.find(it => Number(it.id) === Number(destItemId.value)) || null
})

watch(selectedProposalId, () => {
  sourceItemId.value = null
  destItemId.value = null
  transferAmount.value = 0
})

watch(sourceItemId, (newSrc) => {
  if (newSrc && Number(newSrc) === Number(destItemId.value)) {
    destItemId.value = null
  }
})

// Live Simulation & Anti-Minus Checks
const numericAmount = computed(() => {
  const n = Number(transferAmount.value || 0)
  return Number.isNaN(n) ? 0 : n
})

const exceedsRemaining = computed(() => {
  if (!sourceItem.value) return false
  return numericAmount.value > sourceItem.value._remaining
})

const sourceBudgetAfter = computed(() => {
  if (!sourceItem.value) return 0
  return sourceItem.value._budget - numericAmount.value
})

const sourceRemainingAfter = computed(() => {
  if (!sourceItem.value) return 0
  return sourceItem.value._remaining - numericAmount.value
})

const destBudgetAfter = computed(() => {
  if (!destItem.value) return 0
  return destItem.value._budget + numericAmount.value
})

const destRemainingAfter = computed(() => {
  if (!destItem.value) return 0
  return destItem.value._remaining + numericAmount.value
})

const canSubmit = computed(() => {
  if (!selectedProposal.value || !sourceItem.value || !destItem.value) return false
  if (Number(sourceItem.value.id) === Number(destItem.value.id)) return false
  if (numericAmount.value <= 0) return false
  if (sourceItem.value._remaining <= 0) return false
  if (exceedsRemaining.value || sourceRemainingAfter.value < 0) return false
  if (approvalType.value === 'DOCUMENT' && !memoFile.value) return false
  return !submitting.value
})

function setPercentAmount(pct) {
  if (!sourceItem.value || sourceItem.value._remaining <= 0) return
  transferAmount.value = Math.floor((sourceItem.value._remaining * pct) / 100)
}

function onMemoFileChange(e) {
  const file = e.target?.files?.[0]
  if (file) {
    memoFile.value = file
  }
}

function clearMemoFile() {
  memoFile.value = null
  if (memoInputRef.value) {
    memoInputRef.value.value = ''
  }
}

async function downloadMemoFile(row) {
  try {
    const res = await apiClient.get(`/tna/budget-transfers/${row.id}/memo`, { responseType: 'blob' })
    const url = URL.createObjectURL(res.data)
    const link = document.createElement('a')
    link.href = url
    link.setAttribute('download', row.memo_document_name || `Memo_${row.transfer_code}.pdf`)
    document.body.appendChild(link)
    link.click()
    document.body.removeChild(link)
    URL.revokeObjectURL(url)
  } catch (err) {
    feedback.value = {
      type: 'error',
      text: err.response?.data?.message || l('Failed to download memo document.', 'Gagal mengunduh dokumen memo.')
    }
  }
}

async function submitTransfer() {
  if (!canSubmit.value) return
  const ok = await confirmAction({
    title: l('Confirm Budget Transfer', 'Konfirmasi Transfer Anggaran'),
    message: l(
      `Transfer ${formatRupiah(numericAmount.value)} from ${sourceItem.value?._name} to ${destItem.value?._name}?`,
      `Apakah Anda yakin ingin memindahkan anggaran sebesar ${formatRupiah(numericAmount.value)} dari ${sourceItem.value?._name} ke ${destItem.value?._name}?`
    ),
    confirmText: l('Yes, Process Transfer', 'Ya, Proses Transfer')
  })
  if (!ok) return
  submitting.value = true
  feedback.value = { type: '', text: '' }

  try {
    const formData = new FormData()
    formData.append('tna_proposal_id', String(selectedProposal.value.id))
    formData.append('source_tna_item_id', String(sourceItem.value.id))
    formData.append('destination_tna_item_id', String(destItem.value.id))
    formData.append('transfer_amount', String(numericAmount.value))
    formData.append('approval_type', approvalType.value)
    if (reason.value.trim()) {
      formData.append('reason', reason.value.trim())
    }
    if (memoFile.value) {
      formData.append('memo_document', memoFile.value)
    }

    const { data } = await apiClient.post('/tna/budget-transfers', formData, {
      headers: { 'Content-Type': 'multipart/form-data' }
    })

    feedback.value = {
      type: 'success',
      text: data.message || l('TNA budget transfer completed successfully.', 'Transfer anggaran TNA berhasil diproses.')
    }

    transferAmount.value = 0
    reason.value = ''
    clearMemoFile()
    await fetchData()
    emit('refresh-list')
  } catch (err) {
    feedback.value = {
      type: 'error',
      text: err.response?.data?.message || l('Failed to process TNA budget transfer.', 'Gagal memproses transfer anggaran TNA.')
    }
  } finally {
    submitting.value = false
  }
}

function openWorkflowModal(row, decision) {
  workflowTarget.value = row
  workflowDecision.value = decision
  workflowNotes.value = ''
  showWorkflowModal.value = true
}

async function submitWorkflowAction() {
  if (!workflowTarget.value) return
  const isApprove = workflowDecision.value === 'APPROVE'
  const ok = await confirmAction({
    title: isApprove ? l('Approve Budget Transfer?', 'Setujui Pemindahan Anggaran?') : l('Reject Budget Transfer?', 'Tolak Pemindahan Anggaran?'),
    message: isApprove
      ? l(`Are you sure you want to approve budget transfer ${workflowTarget.value.transfer_code}?`, `Apakah Anda yakin ingin menyetujui pemindahan anggaran ${workflowTarget.value.transfer_code}?`)
      : l(`Are you sure you want to reject budget transfer ${workflowTarget.value.transfer_code}?`, `Apakah Anda yakin ingin menolak pemindahan anggaran ${workflowTarget.value.transfer_code}?`),
    confirmText: isApprove ? l('Yes, Approve', 'Ya, Setujui') : l('Yes, Reject', 'Ya, Tolak'),
    variant: isApprove ? 'primary' : 'danger'
  })
  if (!ok) return

  processingWorkflow.value = true
  try {
    const { data } = await apiClient.post(`/tna/budget-transfers/${workflowTarget.value.id}/workflow-action`, {
      decision: workflowDecision.value,
      notes: workflowNotes.value.trim() || null
    })
    feedback.value = {
      type: 'success',
      text: data.message || l('Transfer approval decision processed.', 'Keputusan persetujuan transfer berhasil diproses.')
    }
    showWorkflowModal.value = false
    workflowTarget.value = null
    await fetchData()
    emit('refresh-list')
  } catch (err) {
    feedback.value = {
      type: 'error',
      text: err.response?.data?.message || l('Failed to process approval decision.', 'Gagal memproses keputusan persetujuan.')
    }
  } finally {
    processingWorkflow.value = false
  }
}

// KPI Stats
const totalTransferredAmount = computed(() => {
  return transfers.value.reduce((s, t) => s + Number(t.transfer_amount || 0), 0)
})

const transferColumns = computed(() => [
  { key: 'transfer_code', label: l('Transfer Code', 'Kode Transfer'), sortable: true, width: '165px' },
  { key: 'transferred_at', label: l('Date & Actor', 'Tanggal & Pelaksana'), sortable: true, width: '160px' },
  { key: 'source_program_name', label: l('Source Program (Before -> After)', 'Program Sumber (Sebelum -> Sesudah)') },
  { key: 'destination_program_name', label: l('Destination Program (Before -> After)', 'Program Destinasi (Sebelum -> Sesudah)') },
  { key: 'transfer_amount', label: l('Transfer Amount', 'Nominal Transfer'), align: 'right', sortable: true, width: '160px' },
  { key: 'reason', label: l('Reason / Notes', 'Alasan / Catatan') },
  { key: 'status', label: l('Approval Status', 'Status Approval'), align: 'center', width: '185px' },
  { key: 'memo_document_name', label: l('Memo Document', 'Dokumen Memo'), align: 'center', width: '150px' }
])
</script>

<template>
  <div class="flex flex-col gap-6 pb-12">

    <!-- Back / Top Info Banner -->
    <div v-if="feedback.text" class="animate-fadeIn">
      <div
        class="px-4 py-3 rounded-2xl text-xs font-semibold flex items-center justify-between shadow-2xs border"
        :class="feedback.type === 'error' ? 'bg-rose-50 text-rose-800 border-rose-200' : 'bg-emerald-50 text-emerald-800 border-emerald-200'"
      >
        <div class="flex items-center gap-2">
          <CheckCircle2 v-if="feedback.type !== 'error'" class="w-4 h-4 text-emerald-600 shrink-0" />
          <AlertTriangle v-else class="w-4 h-4 text-rose-600 shrink-0" />
          <span>{{ feedback.text }}</span>
        </div>
        <button @click="feedback = { type: '', text: '' }" class="font-bold text-base leading-none hover:opacity-70">&times;</button>
      </div>
    </div>

    <!-- KPI Cards -->
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-4">
      <div class="bg-white rounded-2xl p-4 shadow-2xs border border-gray-100 flex items-center gap-3">
        <div class="w-10 h-10 rounded-xl bg-emerald-50 text-emerald-700 flex items-center justify-center shrink-0">
          <ShieldCheck class="w-5 h-5" />
        </div>
        <div>
          <p class="text-[11px] text-gray-400 font-medium">{{ l('Approved & Open TNA', 'TNA Disetujui & Open') }}</p>
          <p class="text-lg font-extrabold text-gray-900">{{ eligibleProposals.length }} {{ l('Document', 'Dokumen') }}</p>
        </div>
      </div>

      <div class="bg-white rounded-2xl p-4 shadow-2xs border border-gray-100 flex items-center gap-3">
        <div class="w-10 h-10 rounded-xl bg-blue-50 text-[#0067AC] flex items-center justify-center shrink-0">
          <ArrowRightLeft class="w-5 h-5" />
        </div>
        <div>
          <p class="text-[11px] text-gray-400 font-medium">{{ l('Executed Transfers', 'Total Pemindahan') }}</p>
          <p class="text-lg font-extrabold text-gray-900">{{ transfers.length }} {{ l('Transfers', 'Transaksi') }}</p>
        </div>
      </div>

      <div class="bg-white rounded-2xl p-4 shadow-2xs border border-gray-100 flex items-center gap-3">
        <div class="w-10 h-10 rounded-xl bg-indigo-50 text-indigo-700 flex items-center justify-center shrink-0">
          <Wallet class="w-5 h-5" />
        </div>
        <div>
          <p class="text-[11px] text-gray-400 font-medium">{{ l('Cumulative Reallocated', 'Total Anggaran Dipindah') }}</p>
          <p class="text-base font-extrabold text-gray-900 font-mono">{{ formatRupiah(totalTransferredAmount) }}</p>
        </div>
      </div>

      <div class="bg-white rounded-2xl p-4 shadow-2xs border border-gray-100 flex items-center gap-3">
        <div class="w-10 h-10 rounded-xl bg-amber-50 text-amber-700 flex items-center justify-center shrink-0">
          <Info class="w-5 h-5" />
        </div>
        <div>
          <p class="text-[11px] text-gray-400 font-medium">{{ l('Selected TNA Remaining', 'Sisa Pagu TNA Terpilih') }}</p>
          <p class="text-base font-extrabold text-amber-700 font-mono">
            {{ selectedProposal ? formatRupiah(selectedProposal.remaining_budget) : 'Rp 0' }}
          </p>
        </div>
      </div>
    </div>

    <!-- Main Transfer Control Panel -->
    <div class="bg-white rounded-3xl p-6 sm:p-8 shadow-sm border border-gray-100 space-y-6">
      <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 border-b border-gray-100 pb-4">
        <div class="flex items-center gap-3">
          <div class="w-11 h-11 rounded-2xl bg-[#EBF4FC] text-[#0067AC] flex items-center justify-center shrink-0">
            <ArrowRightLeft class="w-5 h-5" />
          </div>
          <div>
            <h2 class="text-base font-extrabold text-gray-900">
              {{ l('TNA Budget Transfer Control Form', 'Formulir Pengendalian Transfer Anggaran TNA') }}
            </h2>
            <p class="text-xs text-gray-500">
              {{ l('Reallocate unused remaining budget between programs within an Approved & Open TNA without exceeding remaining ceilings.', 'Pindahkan sisa anggaran (Remaining Budget) antar program pada dokumen TNA yang sudah Disetujui & masih berstatus Open/Aktif tanpa menyebabkan saldo minus.') }}
            </p>
          </div>
        </div>

        <button
          @click="emit('back')"
          class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl border border-gray-200 text-xs font-bold text-gray-600 hover:bg-gray-50 transition self-start sm:self-auto cursor-pointer"
        >
          <ArrowLeft class="w-3.5 h-3.5" />
          <span>{{ l('Back to TNA Directory', 'Kembali ke Daftar TNA') }}</span>
        </button>
      </div>

      <!-- Empty State when no Approved & Open TNA exists -->
      <div v-if="!loading && eligibleProposals.length === 0" class="p-7 rounded-2xl bg-amber-50/70 border border-amber-200 text-center space-y-4">
        <div class="space-y-1.5">
          <AlertTriangle class="w-8 h-8 text-amber-600 mx-auto" />
          <p class="text-sm font-bold text-amber-900">
            {{ l('No Approved & Open TNA available for budget transfer.', 'Belum ada dokumen TNA berstatus Approved & Aktif (Open) untuk transfer anggaran.') }}
          </p>
          <p class="text-xs text-amber-700">
            {{ l('Only TNA proposals with APPROVED workflow status and Active cycle status can perform budget reallocations.', 'Pemindahan anggaran hanya dapat dilakukan pada dokumen TNA yang telah disetujui (APPROVED) dan status siklusnya masih Aktif / Open.') }}
          </p>
        </div>

        <div v-if="proposals.length > 0" class="max-w-2xl mx-auto text-left bg-white rounded-xl border border-amber-200/80 p-3.5 space-y-2">
          <p class="text-[11px] font-extrabold uppercase tracking-wider text-amber-900">
            {{ l('Current TNA Statuses in System:', 'Status Dokumen TNA Saat Ini:') }}
          </p>
          <div
            v-for="p in proposals"
            :key="p.id"
            class="flex flex-wrap items-center justify-between gap-2 px-3 py-2 rounded-lg bg-amber-50/40 border border-amber-100 text-xs"
          >
            <div>
              <span class="font-mono font-bold text-[#0067AC]">{{ p.proposal_code }}</span>
              <span class="text-gray-700 font-semibold ml-2">{{ l('Fiscal Year', 'Tahun') }} {{ p.year }}</span>
              <span class="text-gray-400 ml-1">({{ p.department }})</span>
            </div>
            <div class="flex flex-wrap items-center gap-1.5">
              <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-amber-100 text-amber-800">
                Workflow: {{ p.status }}{{ p.approval_status_badge ? ` (${p.approval_status_badge})` : '' }}
              </span>
              <span
                class="px-2 py-0.5 rounded-full text-[10px] font-bold"
                :class="p.tna_status === 'Aktif' ? 'bg-emerald-50 text-emerald-700' : 'bg-gray-100 text-gray-600'"
              >
                Cycle: {{ p.tna_status || '-' }}
              </span>
            </div>
          </div>
          <div class="pt-1 flex justify-end">
            <button
              type="button"
              @click="emit('back')"
              class="inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-xl bg-[#0067AC] hover:bg-[#00528c] text-white text-xs font-bold transition cursor-pointer"
            >
              <ArrowLeft class="w-3.5 h-3.5" />
              <span>{{ l('Go to TNA Directory to Complete Approval', 'Buka Daftar TNA untuk Selesaikan Approval') }}</span>
            </button>
          </div>
        </div>
      </div>

      <div v-else class="space-y-6">
        <!-- Step 1: Select Approved & Open TNA Document -->
        <div class="bg-[#F8FAFC] p-4 rounded-2xl border border-gray-200/80 space-y-2">
          <label class="block text-[11px] font-bold uppercase tracking-wider text-gray-700">
            {{ l('1. Select Approved & Open TNA Document', '1. Pilih Dokumen TNA (Approved & Status Open / Aktif)') }} <span class="text-rose-500">*</span>
          </label>
          <AppSearchableSelect
            v-model="selectedProposalId"
            :options="proposalOptions"
            :placeholder="l('-- Select Eligible TNA Proposal --', '-- Pilih Dokumen TNA Aktif --')"
            :search-placeholder="l('Search TNA code or year...', 'Cari kode atau tahun TNA...')"
            input-class="bg-white rounded-xl px-4 py-2.5 border-gray-200 text-xs font-bold text-gray-900"
          />
        </div>

        <!-- Step 2: Source vs Destination Programs (with Existing Balances & Live Anti-Minus Simulation) -->
        <div class="grid grid-cols-1 lg:grid-cols-2 gap-5">
          <!-- SOURCE PROGRAM CARD -->
          <div class="rounded-2xl border border-rose-200/80 bg-rose-50/20 p-5 space-y-4">
            <div class="flex items-center justify-between">
              <div class="flex items-center gap-2">
                <div class="w-8 h-8 rounded-xl bg-rose-100 text-rose-700 flex items-center justify-center">
                  <TrendingDown class="w-4 h-4" />
                </div>
                <div>
                  <span class="text-[10px] font-bold uppercase tracking-wider text-rose-600 block">{{ l('Source (Sender)', 'Sumber (Pengirim)') }}</span>
                  <h3 class="text-xs font-extrabold text-gray-900">{{ l('Source Training Program', 'Program Pelatihan Sumber') }}</h3>
                </div>
              </div>
              <span v-if="sourceItem" class="text-[10px] font-bold px-2.5 py-0.5 rounded-full bg-white border border-rose-200 text-rose-700">
                {{ l('Max Transfer:', 'Maks. Transfer:') }} {{ formatRupiah(sourceItem._remaining) }}
              </span>
            </div>

            <AppSearchableSelect
              v-model="sourceItemId"
              :options="sourceItemOptions"
              :placeholder="l('-- Select Source Program --', '-- Pilih Program Sumber --')"
              :search-placeholder="l('Search program title or category...', 'Cari nama program atau kategori...')"
              input-class="bg-white rounded-xl px-3.5 py-2.5 border-gray-200 text-xs font-semibold"
            />

            <!-- Existing Balance Box -->
            <div v-if="sourceItem" class="bg-white rounded-xl p-4 border border-gray-200/80 space-y-2.5 text-xs">
              <p class="text-[10px] font-bold uppercase tracking-wider text-gray-400">{{ l('Existing Program Budget', 'Nilai Eksisting Program Sumber') }}</p>
              <div class="flex items-center justify-between">
                <span class="text-gray-500">{{ l('Existing Projection', 'Proyeksi Eksisting') }}</span>
                <span class="font-mono font-bold text-gray-900">{{ formatRupiah(sourceItem._budget) }}</span>
              </div>
              <div class="flex items-center justify-between">
                <span class="text-gray-500">{{ l('Existing Realization', 'Realisasi Eksisting') }}</span>
                <span class="font-mono font-bold text-emerald-700">{{ formatRupiah(sourceItem._realization) }}</span>
              </div>
              <div class="flex items-center justify-between pt-2 border-t border-gray-100">
                <span class="font-bold text-gray-700">{{ l('Remaining Budget', 'Sisa Budget') }}</span>
                <span class="font-mono font-extrabold text-amber-700 text-sm">{{ formatRupiah(sourceItem._remaining) }}</span>
              </div>

              <!-- Live Preview After Transfer -->
              <div
                v-if="numericAmount > 0"
                class="mt-2 pt-2.5 border-t border-dashed space-y-1.5"
                :class="exceedsRemaining ? 'border-rose-300 text-rose-700' : 'border-gray-200 text-gray-700'"
              >
                <p class="text-[10px] font-bold uppercase tracking-wider">{{ l('After Transfer Simulation', 'Simulasi Setelah Transfer') }}</p>
                <div class="flex items-center justify-between">
                  <span>{{ l('New Projection', 'Proyeksi Baru') }}</span>
                  <span class="font-mono font-bold">{{ formatRupiah(sourceBudgetAfter) }}</span>
                </div>
                <div class="flex items-center justify-between">
                  <span class="font-bold">{{ l('Remaining After', 'Remaining Budget Baru') }}</span>
                  <span
                    class="font-mono font-extrabold text-sm"
                    :class="sourceRemainingAfter < 0 ? 'text-rose-600' : 'text-[#0067AC]'"
                  >
                    {{ formatRupiah(sourceRemainingAfter) }}
                  </span>
                </div>
              </div>
            </div>
          </div>

          <!-- DESTINATION PROGRAM CARD -->
          <div class="rounded-2xl border border-emerald-200/80 bg-emerald-50/20 p-5 space-y-4">
            <div class="flex items-center justify-between">
              <div class="flex items-center gap-2">
                <div class="w-8 h-8 rounded-xl bg-emerald-100 text-emerald-700 flex items-center justify-center">
                  <TrendingUp class="w-4 h-4" />
                </div>
                <div>
                  <span class="text-[10px] font-bold uppercase tracking-wider text-emerald-700 block">{{ l('Destination (Receiver)', 'Destinasi (Penerima)') }}</span>
                  <h3 class="text-xs font-extrabold text-gray-900">{{ l('Destination Training Program', 'Program Pelatihan Destinasi') }}</h3>
                </div>
              </div>
            </div>

            <AppSearchableSelect
              v-model="destItemId"
              :options="destItemOptions"
              :placeholder="l('-- Select Destination Program --', '-- Pilih Program Destinasi --')"
              :search-placeholder="l('Search destination program...', 'Cari program destinasi...')"
              input-class="bg-white rounded-xl px-3.5 py-2.5 border-gray-200 text-xs font-semibold"
            />

            <!-- Existing Balance Box -->
            <div v-if="destItem" class="bg-white rounded-xl p-4 border border-gray-200/80 space-y-2.5 text-xs">
              <p class="text-[10px] font-bold uppercase tracking-wider text-gray-400">{{ l('Existing Program Budget', 'Nilai Eksisting Program Destinasi') }}</p>
              <div class="flex items-center justify-between">
                <span class="text-gray-500">{{ l('Existing Projection', 'Proyeksi Eksisting') }}</span>
                <span class="font-mono font-bold text-gray-900">{{ formatRupiah(destItem._budget) }}</span>
              </div>
              <div class="flex items-center justify-between">
                <span class="text-gray-500">{{ l('Existing Realization', 'Realisasi Eksisting') }}</span>
                <span class="font-mono font-bold text-emerald-700">{{ formatRupiah(destItem._realization) }}</span>
              </div>
              <div class="flex items-center justify-between pt-2 border-t border-gray-100">
                <span class="font-bold text-gray-700">{{ l('Remaining Budget', 'Sisa Budget') }}</span>
                <span class="font-mono font-extrabold text-amber-700 text-sm">{{ formatRupiah(destItem._remaining) }}</span>
              </div>

              <!-- Live Preview After Transfer -->
              <div v-if="numericAmount > 0" class="mt-2 pt-2.5 border-t border-dashed border-emerald-200 space-y-1.5 text-emerald-800">
                <p class="text-[10px] font-bold uppercase tracking-wider">{{ l('After Transfer Simulation', 'Simulasi Setelah Transfer') }}</p>
                <div class="flex items-center justify-between">
                  <span>{{ l('New Projection', 'Proyeksi Baru') }}</span>
                  <span class="font-mono font-bold">{{ formatRupiah(destBudgetAfter) }}</span>
                </div>
                <div class="flex items-center justify-between">
                  <span class="font-bold">{{ l('Remaining After', 'Remaining Budget Baru') }}</span>
                  <span class="font-mono font-extrabold text-sm text-emerald-700">{{ formatRupiah(destRemainingAfter) }}</span>
                </div>
              </div>
            </div>
          </div>
        </div>

        <!-- Step 3: Transfer Amount & Reason -->
        <div class="bg-[#F8FAFC] p-5 rounded-2xl border border-gray-200/80 space-y-4">
          <div class="grid grid-cols-1 lg:grid-cols-2 gap-5 items-start">
            <div class="space-y-2">
              <div class="flex items-center justify-between">
                <label class="text-[11px] font-bold uppercase tracking-wider text-gray-700">
                  {{ l('3. Budget Transfer Amount (IDR)', '3. Nominal Pemindahan Anggaran (Rp)') }} <span class="text-rose-500">*</span>
                </label>
                <div v-if="sourceItem && sourceItem._remaining > 0" class="flex items-center gap-1">
                  <button type="button" @click="setPercentAmount(25)" class="px-2 py-0.5 rounded-md bg-white border border-gray-200 hover:border-[#0067AC] text-[10px] font-bold text-gray-600 hover:text-[#0067AC] cursor-pointer">25%</button>
                  <button type="button" @click="setPercentAmount(50)" class="px-2 py-0.5 rounded-md bg-white border border-gray-200 hover:border-[#0067AC] text-[10px] font-bold text-gray-600 hover:text-[#0067AC] cursor-pointer">50%</button>
                  <button type="button" @click="setPercentAmount(100)" class="px-2 py-0.5 rounded-md bg-blue-50 border border-blue-200 hover:bg-[#0067AC] hover:text-white text-[10px] font-bold text-[#0067AC] cursor-pointer">{{ l('Max 100%', 'Maks 100%') }}</button>
                </div>
              </div>

              <AppNumberInput
                v-model="transferAmount"
                prefix="Rp"
                placeholder="0"
              />

              <p v-if="exceedsRemaining" class="text-xs font-bold text-rose-600 flex items-center gap-1.5 mt-1">
                <AlertTriangle class="w-3.5 h-3.5 shrink-0" />
                <span>
                  {{ l(
                    `Amount exceeds source Remaining Budget (${formatRupiah(sourceItem?._remaining)}). Budget cannot become negative.`,
                    `Nominal melebihi Remaining Budget sumber (${formatRupiah(sourceItem?._remaining)}). Sisa anggaran tidak boleh minus!`
                  ) }}
                </span>
              </p>
              <p v-else-if="sourceItem && sourceItem._remaining <= 0" class="text-xs font-bold text-amber-700 flex items-center gap-1.5 mt-1">
                <AlertTriangle class="w-3.5 h-3.5 shrink-0" />
                <span>{{ l('Source program has Rp 0 Remaining Budget.', 'Program sumber memiliki Remaining Budget Rp 0.') }}</span>
              </p>
              <p v-else class="text-[11px] text-gray-400">
                {{ l('Remaining budget after transfer must be >= Rp 0.', 'Sisa anggaran setelah pemindahan minimal Rp 0 (tidak boleh minus).') }}
              </p>
            </div>

            <div class="space-y-2">
              <label class="text-[11px] font-bold uppercase tracking-wider text-gray-700 block">
                {{ l('Transfer Reason / Justification Notes', 'Alasan / Catatan Pemindahan Anggaran') }}
              </label>
              <textarea
                v-model="reason"
                rows="3"
                :placeholder="l('e.g. Reallocating remaining budget from PRG-CYBER-01 after training completion to Cloud Native Banking Migration...', 'Contoh: Optimalisasi sisa anggaran PRG-CYBER-01 setelah selesai pelaksanaan untuk mendukung program Cloud Native Banking Migration...')"
                class="w-full bg-white rounded-xl px-3.5 py-2.5 border border-gray-200 focus:border-[#0067AC] focus:outline-none text-xs text-gray-800"
              ></textarea>
            </div>
          </div>

          <!-- Approval Mode Switcher (With Document vs Without Document) -->
          <div class="space-y-2.5 pt-2 border-t border-gray-200/70">
            <label class="text-[11px] font-bold uppercase tracking-wider text-gray-700 block">
              {{ l('Approval Mode', 'Metode Approval') }} <span class="text-rose-500">*</span>
            </label>
            <div class="flex flex-wrap items-center gap-2">
              <button
                type="button"
                @click="approvalType = 'DOCUMENT'"
                class="px-3.5 py-2 rounded-xl text-xs font-bold transition cursor-pointer border"
                :class="approvalType === 'DOCUMENT' ? 'bg-[#0067AC] text-white border-[#0067AC] shadow-xs' : 'bg-white text-gray-700 border-gray-200 hover:bg-gray-100'"
              >
                {{ l('Approve With Document (Instant)', 'Approval Dengan Dokumen (Langsung Disetujui)') }}
              </button>
              <button
                type="button"
                @click="approvalType = 'WORKFLOW'"
                class="px-3.5 py-2 rounded-xl text-xs font-bold transition cursor-pointer border"
                :class="approvalType === 'WORKFLOW' ? 'bg-[#0067AC] text-white border-[#0067AC] shadow-xs' : 'bg-white text-gray-700 border-gray-200 hover:bg-gray-100'"
              >
                {{ l('Approve Without Document (Requires Approval)', 'Approval Tanpa Dokumen (Menunggu Persetujuan)') }}
              </button>
            </div>
          </div>

          <!-- Upload Dokumen Memo (Required for DOCUMENT, Optional for WORKFLOW) -->
          <div v-if="approvalType === 'DOCUMENT'" class="space-y-2 pt-2 border-t border-gray-200/70">
            <label class="text-[11px] font-bold uppercase tracking-wider text-gray-700 block">
              {{ l('Supporting Memo Document (PDF / Word / Image)', 'Upload Dokumen Memo Pendukung (PDF / Word / Gambar)') }} <span class="text-rose-500">*</span>
            </label>
            <div class="flex flex-col sm:flex-row sm:items-center gap-3">
              <label class="inline-flex items-center gap-2 px-4 py-2.5 rounded-xl bg-white hover:bg-blue-50 text-[#0067AC] border border-blue-200 text-xs font-bold cursor-pointer transition shadow-2xs shrink-0 self-start">
                <Upload class="w-4 h-4" />
                <span>{{ memoFile ? l('Replace Memo File', 'Ganti File Memo') : l('Select Memo File', 'Pilih Dokumen Memo') }}</span>
                <input
                  ref="memoInputRef"
                  type="file"
                  accept=".pdf,.doc,.docx,.jpg,.jpeg,.png"
                  class="hidden"
                  @change="onMemoFileChange"
                />
              </label>

              <div v-if="memoFile" class="flex items-center gap-2 px-3.5 py-2 rounded-xl bg-blue-50/70 border border-blue-200 text-xs text-[#002855] font-semibold">
                <FileText class="w-4 h-4 text-[#0067AC] shrink-0" />
                <span class="truncate max-w-[260px]" :title="memoFile.name">{{ memoFile.name }}</span>
                <button
                  type="button"
                  @click="clearMemoFile"
                  class="p-0.5 rounded-full hover:bg-blue-100 text-gray-500 hover:text-rose-600 transition cursor-pointer"
                  :title="l('Remove file', 'Hapus file')"
                >
                  <X class="w-3.5 h-3.5" />
                </button>
              </div>
              <span v-else class="text-[11px] text-amber-700 font-semibold">
                {{ l('Required for instant approval with document. Max 15 MB (PDF, DOC, DOCX, JPG, PNG).', 'Wajib diunggah untuk approval dengan dokumen. Maks 15 MB (PDF, DOC, DOCX, JPG, PNG).') }}
              </span>
            </div>
          </div>

          <div v-else class="p-3.5 rounded-xl bg-amber-50/70 border border-amber-200 text-xs text-amber-800 flex items-start gap-2">
            <Info class="w-4 h-4 text-amber-600 shrink-0 mt-0.5" />
            <span>
              {{ l(
                'Without a memo document, this transfer request will be saved as Pending Approval (SUBMITTED) and budget balances will update once approved in the history table below.',
                'Tanpa dokumen memo, pengajuan transfer akan berstatus Menunggu Persetujuan (SUBMITTED) dan saldo anggaran baru berpindah setelah disetujui pada tabel riwayat di bawah.'
              ) }}
            </span>
          </div>

          <div class="flex items-center justify-end gap-3 pt-3 border-t border-gray-200/70">
            <button
              type="button"
              @click="submitTransfer"
              :disabled="!canSubmit"
              class="px-6 py-2.5 rounded-xl bg-[#0067AC] hover:bg-[#00528c] text-white font-bold text-xs shadow-xs transition flex items-center gap-2 cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed"
            >
              <RefreshCw v-if="submitting" class="w-4 h-4 animate-spin" />
              <ArrowRightLeft v-else class="w-4 h-4" />
              <span>{{ submitting ? l('Processing Transfer...', 'Memproses Transfer...') : l('Execute TNA Budget Transfer', 'Proses Transfer Anggaran TNA') }}</span>
            </button>
          </div>
        </div>
      </div>
    </div>

    <!-- Transfer History Table -->
    <div class="bg-white rounded-3xl p-6 shadow-sm border border-gray-100 space-y-4">
      <div class="flex items-center justify-between border-b border-gray-100 pb-3">
        <div class="flex items-center gap-2.5">
          <div class="w-9 h-9 rounded-xl bg-blue-50 text-[#0067AC] flex items-center justify-center">
            <History class="w-4 h-4" />
          </div>
          <div>
            <h3 class="text-sm font-extrabold text-gray-900">{{ l('TNA Budget Transfer History', 'Riwayat Pemindahan Anggaran TNA') }}</h3>
            <p class="text-[11px] text-gray-400">{{ l('Complete snapshot log of source and destination balances before and after reallocation', 'Catatan lengkap nilai eksisting sebelum dan sesudah pemindahan antar program TNA') }}</p>
          </div>
        </div>
      </div>

      <DataTable
        :data="transfers"
        :columns="transferColumns"
        export-filename="riwayat_transfer_anggaran_tna"
        :default-per-page="10"
        :show-date-range="false"
      >
        <template #cell-transfer_code="{ row }">
          <div>
            <span class="font-mono font-extrabold text-[#0067AC] text-xs block">{{ row.transfer_code }}</span>
            <span class="text-[10px] text-gray-400">{{ row.proposal?.proposal_code || `TNA #${row.tna_proposal_id}` }}</span>
          </div>
        </template>

        <template #cell-transferred_at="{ row }">
          <div class="text-xs">
            <span class="font-semibold text-gray-800 block">{{ formatDateTime(row.transferred_at || row.created_at) }}</span>
            <span class="text-[10px] text-gray-400">{{ row.transferred_by?.name || 'System Admin' }}</span>
          </div>
        </template>

        <template #cell-source_program_name="{ row }">
          <div class="text-xs space-y-0.5 max-w-[220px]">
            <span class="font-bold text-gray-900 block truncate">{{ row.source_program_name }}</span>
            <span class="text-[10px] font-mono text-rose-700 block">
              {{ formatRupiah(row.source_budget_before) }} <ArrowRight class="w-2.5 h-2.5 inline" /> {{ formatRupiah(row.source_budget_after) }}
            </span>
          </div>
        </template>

        <template #cell-destination_program_name="{ row }">
          <div class="text-xs space-y-0.5 max-w-[220px]">
            <span class="font-bold text-gray-900 block truncate">{{ row.destination_program_name }}</span>
            <span class="text-[10px] font-mono text-emerald-700 block">
              {{ formatRupiah(row.dest_budget_before) }} <ArrowRight class="w-2.5 h-2.5 inline" /> {{ formatRupiah(row.dest_budget_after) }}
            </span>
          </div>
        </template>

        <template #cell-transfer_amount="{ row }">
          <span class="font-mono font-extrabold text-[#0067AC]">{{ formatRupiah(row.transfer_amount) }}</span>
        </template>

        <template #cell-reason="{ row }">
          <span class="text-xs text-gray-600 block truncate max-w-[220px]">{{ row.reason || '-' }}</span>
        </template>

        <template #cell-status="{ row }">
          <div class="flex flex-col items-center gap-1.5">
            <span
              class="inline-flex items-center px-2.5 py-0.5 rounded-full text-[10px] font-bold border"
              :class="row.status === 'APPROVED' ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : row.status === 'REJECTED' ? 'bg-rose-50 text-rose-700 border-rose-200' : 'bg-amber-50 text-amber-700 border-amber-200'"
            >
              {{ row.status === 'APPROVED' ? l('APPROVED', 'DISETUJUI') : row.status === 'REJECTED' ? l('REJECTED', 'DITOLAK') : l('PENDING APPROVAL', 'MENUNGGU APPROVAL') }}
            </span>
            <span class="text-[10px] text-gray-400">
              {{ row.approval_type === 'WORKFLOW' ? l('Without Document', 'Tanpa Dokumen') : l('With Document', 'Dengan Dokumen') }}
            </span>
            <div v-if="row.status === 'SUBMITTED' && canApproveTransfer" class="flex items-center gap-1 pt-0.5">
              <button
                type="button"
                @click="openWorkflowModal(row, 'APPROVE')"
                class="px-2.5 py-1 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white text-[10px] font-bold transition cursor-pointer"
              >
                {{ l('Approve', 'Setujui') }}
              </button>
              <button
                type="button"
                @click="openWorkflowModal(row, 'REJECT')"
                class="px-2.5 py-1 rounded-lg bg-rose-50 hover:bg-rose-100 text-rose-700 border border-rose-200 text-[10px] font-bold transition cursor-pointer"
              >
                {{ l('Reject', 'Tolak') }}
              </button>
            </div>
          </div>
        </template>

        <template #cell-memo_document_name="{ row }">
          <button
            v-if="row.memo_document_name"
            type="button"
            @click="downloadMemoFile(row)"
            class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-blue-50 hover:bg-blue-100 text-[#0067AC] text-[11px] font-bold border border-blue-200 transition cursor-pointer"
            :title="row.memo_document_name"
          >
            <FileText class="w-3.5 h-3.5 shrink-0" />
            <span class="truncate max-w-[100px]">{{ row.memo_document_name }}</span>
          </button>
          <span v-else class="text-xs text-gray-400">-</span>
        </template>
      </DataTable>
    </div>

    <AuditTrailPanel entity-types="TnaProposal" />

    <!-- Workflow Approval Modal (Approve / Reject Without Document) -->
    <div v-if="showWorkflowModal && workflowTarget" class="fixed inset-0 z-50 bg-black/40 backdrop-blur-xs flex items-center justify-center p-4">
      <div class="bg-white rounded-3xl shadow-xl border border-gray-100 w-full max-w-md p-6 space-y-4 text-xs">
        <div class="flex items-center justify-between border-b border-gray-100 pb-3">
          <div class="flex items-center gap-2">
            <CheckCircle2 v-if="workflowDecision === 'APPROVE'" class="w-5 h-5 text-emerald-600" />
            <XCircle v-else class="w-5 h-5 text-rose-600" />
            <h3 class="text-sm font-extrabold text-[#002855]">
              {{ workflowDecision === 'APPROVE' ? l('Approve Budget Transfer', 'Setujui Pemindahan Anggaran') : l('Reject Budget Transfer', 'Tolak Pemindahan Anggaran') }}
            </h3>
          </div>
          <button type="button" @click="showWorkflowModal = false" class="p-1 text-gray-400 hover:text-gray-600 cursor-pointer">
            <X class="w-4 h-4" />
          </button>
        </div>

        <div class="bg-gray-50 rounded-2xl p-3.5 border border-gray-100 space-y-1.5">
          <div class="flex justify-between">
            <span class="text-gray-500">{{ l('Transfer Code:', 'Kode Transfer:') }}</span>
            <span class="font-mono font-bold text-[#0067AC]">{{ workflowTarget.transfer_code }}</span>
          </div>
          <div class="flex justify-between">
            <span class="text-gray-500">{{ l('Amount:', 'Nominal:') }}</span>
            <span class="font-mono font-extrabold text-gray-900">{{ formatRupiah(workflowTarget.transfer_amount) }}</span>
          </div>
        </div>

        <div class="space-y-1.5">
          <label class="font-bold text-gray-700 block">{{ l('Approval Notes (Optional)', 'Catatan Persetujuan (Opsional)') }}</label>
          <textarea
            v-model="workflowNotes"
            rows="3"
            :placeholder="l('Enter approval or rejection notes...', 'Masukkan catatan persetujuan atau penolakan...')"
            class="w-full rounded-xl border border-gray-200 px-3 py-2 text-xs focus:border-[#0067AC] focus:outline-none"
          ></textarea>
        </div>

        <div class="flex justify-end gap-2 pt-2">
          <button
            type="button"
            @click="showWorkflowModal = false"
            class="px-4 py-2 rounded-xl border border-gray-200 text-gray-600 font-bold hover:bg-gray-50 cursor-pointer"
          >
            {{ l('Cancel', 'Batal') }}
          </button>
          <button
            type="button"
            :disabled="processingWorkflow"
            @click="submitWorkflowAction"
            class="px-5 py-2 rounded-xl text-white font-bold cursor-pointer disabled:opacity-50"
            :class="workflowDecision === 'APPROVE' ? 'bg-emerald-600 hover:bg-emerald-700' : 'bg-rose-600 hover:bg-rose-700'"
          >
            {{ processingWorkflow ? l('Processing...', 'Memproses...') : (workflowDecision === 'APPROVE' ? l('Confirm Approve', 'Konfirmasi Setujui') : l('Confirm Reject', 'Konfirmasi Tolak')) }}
          </button>
        </div>
      </div>
    </div>
  </div>
</template>
