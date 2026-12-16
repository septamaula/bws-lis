<script setup>
import { ref, computed, onMounted, watch } from 'vue'
import {
  Receipt,
  Download,
  ShieldCheck,
  CheckCircle2,
  XCircle,
  RotateCcw,
  Clock,
  AlertCircle,
  Layers,
  Users,
  Wallet,
  Edit3,
  Send
} from 'lucide-vue-next'
import apiClient from '@/api/client'
import SubpageHeader from '@/components/SubpageHeader.vue'
import { useAuthStore } from '@/stores/auth'
import { useI18n } from '@/i18n'

const { l } = useI18n()
const auth = useAuthStore()

const props = defineProps({
  transactionId: {
    type: [Number, String],
    required: true
  },
  initialSuccessMessage: {
    type: String,
    default: ''
  }
})

const emit = defineEmits(['back', 'edit', 'refresh-list', 'open-payment-details'])

const loading = ref(true)
const trx = ref(null)
const flowSteps = ref([])
const approvalHistories = ref([])
const showSubmitConfirmModal = ref(false)
const submittingDraft = ref(false)

const feedback = ref({
  type: props.initialSuccessMessage ? 'success' : '',
  message: props.initialSuccessMessage || ''
})

const approvalAction = ref('APPROVE')
const approvalNotes = ref('')
const submittingApproval = ref(false)
const downloadingIdx = ref(null)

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

async function fetchTransactionDetail() {
  loading.value = true
  try {
    const { data } = await apiClient.get(`/transactions/${props.transactionId}`)
    trx.value = data.transaction
    flowSteps.value = data.flow_steps || []
    approvalHistories.value = data.approval_histories || []
  } catch (err) {
    feedback.value = {
      type: 'error',
      message: err.response?.data?.message || l('Failed to load transaction detail.', 'Gagal memuat detail transaksi.')
    }
  } finally {
    loading.value = false
  }
}

onMounted(() => {
  fetchTransactionDetail()
})

watch(() => props.transactionId, () => {
  fetchTransactionDetail()
})

const statusBadgeClass = computed(() => {
  if (!trx.value) return 'bg-gray-100 text-gray-700 border-gray-200'
  if (trx.value.status === 'APPROVED') return 'bg-emerald-50 text-emerald-700 border-emerald-200'
  if (trx.value.status === 'REJECTED') return 'bg-rose-50 text-rose-700 border-rose-200'
  if (trx.value.status === 'DRAFT') return 'bg-gray-100 text-gray-700 border-gray-300'
  if (trx.value.status === 'REVISED') return 'bg-orange-50 text-orange-700 border-orange-200'
  return 'bg-amber-50 text-amber-800 border-amber-200'
})

const currentStep = computed(() => {
  if (!trx.value || !flowSteps.value.length) return null
  return flowSteps.value.find(s => Number(s.step_order) === Number(trx.value.current_step_order || 1)) || null
})

const isOwnSubmission = computed(() =>
  Boolean(trx.value && auth.user && Number(trx.value.maker_id) === Number(auth.user.id))
)

const isSuperAdmin = computed(() =>
  auth.user?.role_name === 'Super Admin' || Boolean(auth.user?.level?.is_admin)
)

const canEditTransaction = computed(() => {
  if (!trx.value || ['APPROVED', 'REJECTED'].includes(trx.value.status)) return false
  return isSuperAdmin.value || isOwnSubmission.value || ['DRAFT', 'REVISED'].includes(trx.value.status)
})

const canSubmitDraft = computed(() => {
  if (!trx.value || !['DRAFT', 'REVISED'].includes(trx.value.status)) return false
  return isSuperAdmin.value || isOwnSubmission.value
})

const canApprove = computed(() => {
  if (!trx.value) return false
  if (!['PENDING_APPROVAL', 'REVISED'].includes(trx.value.status)) return false
  if (isOwnSubmission.value) return false
  const role = auth.user?.role_name
  if (role === 'Super Admin' || auth.user?.level?.is_admin) return true
  if (!currentStep.value) return role === 'HC Learning Head (Checker)'
  return currentStep.value.role_name === role
})

// Summarize unique-budget Pagu & overall variance across all termins in this transaction
const budgetSummaryMetrics = computed(() => {
  const lines = Array.isArray(trx.value?.claim_lines) ? trx.value.claim_lines : []
  if (lines.length === 0) {
    const prog = trx.value?.training_program || trx.value?.training_class?.program
    const pagu = prog && Number(prog.total_budget || 0) > 0 ? Number(prog.total_budget) : null
    const variance = pagu !== null ? (pagu - Number(prog.realization_amount || trx.value?.amount || 0)) : null
    return { pagu, variance }
  }
  const byKey = {}
  lines.forEach((cl) => {
    const groupKey = trx.value?.claim_scope === 'EMPLOYEE'
      ? `${cl.class_enrollment_id || trx.value?.class_enrollment_id || 'emp'}::${cl.budget_key}`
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
  const variance = entries.reduce((s, g) => s + (g.base - (g.initialBefore + g.claimedInTrx)), 0)
  return { pagu, variance }
})

const targetParticipantLabel = computed(() => {
  const names = [...new Set((trx.value?.claim_lines || []).map(cl => cl.participant_name).filter(Boolean))]
  if (names.length > 1) return `${names.length} ${l('Employees', 'Karyawan')} (${names.join(', ')})`
  if (names.length === 1) return names[0]
  return trx.value?.enrollment?.participant_name || 'Employee'
})

async function downloadLineReceipt(lineIdx = null, fileName = null) {
  if (!trx.value) return
  downloadingIdx.value = lineIdx !== null ? lineIdx : 'main'
  try {
    const res = await apiClient.get(`/transactions/${trx.value.id}/receipt`, {
      params: lineIdx !== null ? { line_index: lineIdx } : {},
      responseType: 'blob'
    })
    const blob = new Blob([res.data], { type: res.headers['content-type'] || 'application/octet-stream' })
    const url = window.URL.createObjectURL(blob)
    const link = document.createElement('a')
    link.href = url
    link.setAttribute('download', fileName || trx.value.receipt_file_name || `${trx.value.trx_number}_bukti`)
    document.body.appendChild(link)
    link.click()
    link.parentNode.removeChild(link)
    window.URL.revokeObjectURL(url)
  } catch (err) {
    feedback.value = {
      type: 'error',
      message: err.response?.data?.message || l('Failed to download receipt file.', 'Gagal mengunduh berkas bukti.')
    }
  } finally {
    downloadingIdx.value = null
  }
}

async function submitWorkflowAction() {
  if (!approvalNotes.value.trim()) {
    feedback.value = { type: 'error', message: l('Authorization notes are required.', 'Catatan otorisasi wajib diisi.') }
    return
  }
  submittingApproval.value = true
  feedback.value = { type: '', message: '' }
  try {
    const { data } = await apiClient.post(`/transactions/${trx.value.id}/workflow-action`, {
      decision: approvalAction.value,
      notes: approvalNotes.value.trim()
    })
    feedback.value = {
      type: 'success',
      message: data.message || l('Multi-approval decision saved.', 'Keputusan Multi-Approval berhasil disimpan.')
    }
    approvalNotes.value = ''
    trx.value = data.transaction || trx.value
    flowSteps.value = data.flow_steps || flowSteps.value
    approvalHistories.value = data.approval_histories || approvalHistories.value
    emit('refresh-list')
  } catch (err) {
    feedback.value = {
      type: 'error',
      message: err.response?.data?.message || l('Authorization action failed.', 'Proses otorisasi gagal.')
    }
  } finally {
    submittingApproval.value = false
  }
}

async function confirmSubmitDraftToApproval() {
  if (!trx.value) return
  showSubmitConfirmModal.value = false
  submittingDraft.value = true
  feedback.value = { type: '', message: '' }
  try {
    const { data } = await apiClient.post(`/transactions/${trx.value.id}/submit`)
    trx.value = data.transaction || trx.value
    flowSteps.value = data.flow_steps || flowSteps.value
    approvalHistories.value = data.approval_histories || approvalHistories.value
    emit('refresh-list')
    emit('open-payment-details', data.message || l('Disposition sent to Payment Details for Approval 1.', 'Disposisi berhasil dikirim ke Detail Pembayaran untuk proses persetujuan.'))
  } catch (err) {
    feedback.value = {
      type: 'error',
      message: err.response?.data?.message || l('Failed to submit transaction.', 'Gagal mengajukan transaksi ke approval.')
    }
  } finally {
    submittingDraft.value = false
  }
}
</script>

<template>
  <div class="space-y-6">
    <SubpageHeader
      :back-label="$l('Back to Transactions List', 'Kembali ke Daftar Transaksi')"
      :title="trx ? `${trx.trx_number} — ${trx.description}` : $l('Transaction Detail', 'Rincian Transaksi')"
      :badge="trx?.claim_scope === 'BULKY' ? $l('Payment (Company / Vendor)', 'Pembayaran (Perusahaan / Vendor)') : $l('Claim / Reimburse (Employee)', 'Klaim / Reimburse (Karyawan)')"
      :subtitle="trx?.training_program ? `${trx.training_program.program_code} — ${trx.training_program.title}` : ''"
      :status-badge="trx?.approval_status_badge || trx?.status || ''"
      :status-class="statusBadgeClass"
      @back="emit('back')"
    >
      <template #actions>
        <div v-if="trx" class="flex items-center gap-2">
          <button
            v-if="canEditTransaction"
            type="button"
            @click="emit('edit', trx.id)"
            class="px-4 py-2 rounded-full bg-white hover:bg-gray-50 text-gray-700 border border-gray-200 font-bold text-xs flex items-center gap-1.5 shadow-2xs transition cursor-pointer"
          >
            <Edit3 class="w-3.5 h-3.5 text-[#0067AC]" />
            <span>{{ $l('Edit', 'Ubah') }}</span>
          </button>
          <button
            v-if="canSubmitDraft"
            type="button"
            @click="showSubmitConfirmModal = true"
            :disabled="submittingDraft"
            class="px-5 py-2 rounded-full bg-[#0067AC] hover:bg-[#00528c] text-white font-bold text-xs flex items-center gap-1.5 shadow-xs transition cursor-pointer disabled:opacity-50"
          >
            <Send class="w-3.5 h-3.5" />
            <span>{{ submittingDraft ? $l('Sending...', 'Mengirim...') : $l('Send Disposition to Approval', 'Kirim Disposisi ke Persetujuan') }}</span>
          </button>
          <button
            v-else-if="trx.status === 'PENDING_APPROVAL'"
            type="button"
            @click="emit('open-payment-details', '')"
            class="px-4 py-2 rounded-full bg-[#EBF4FC] hover:bg-blue-100 text-[#0067AC] border border-blue-200 font-bold text-xs flex items-center gap-1.5 transition cursor-pointer"
          >
            <ShieldCheck class="w-3.5 h-3.5" />
            <span>{{ $l('Open in Payment Details', 'Buka di Detail Pembayaran') }}</span>
          </button>
        </div>
      </template>
    </SubpageHeader>

    <div
      v-if="feedback.message"
      class="p-4 rounded-2xl text-xs font-semibold flex items-center gap-2.5 border shadow-2xs"
      :class="feedback.type === 'error' ? 'bg-rose-50 text-rose-800 border-rose-200' : 'bg-emerald-50 text-emerald-800 border-emerald-200'"
    >
      <AlertCircle v-if="feedback.type === 'error'" class="w-4 h-4 shrink-0" />
      <CheckCircle2 v-else class="w-4 h-4 shrink-0" />
      <span>{{ feedback.message }}</span>
    </div>

    <div v-if="loading" class="p-10 text-center text-xs text-gray-400">
      {{ $l('Loading transaction & multi-approval history...', 'Memuat detail transaksi & riwayat multi-approval...') }}
    </div>

    <template v-else-if="trx">
      <!-- TOP METRICS STRIP -->
      <div class="grid grid-cols-2 lg:grid-cols-4 gap-4">
        <div class="bg-white rounded-2xl p-4 border border-gray-100 shadow-2xs">
          <p class="text-[11px] font-medium text-gray-400">{{ $l('Total Submission Amount', 'Total Nominal Pengajuan') }}</p>
          <p class="text-lg font-extrabold font-mono text-[#0067AC] mt-0.5">{{ formatRupiah(trx.amount) }}</p>
          <p class="text-[10px] text-gray-500 mt-0.5">{{ (trx.claim_lines || []).length || 1 }} {{ $l('Payment Termin(s)', 'Termin Pembayaran') }}</p>
        </div>

        <div class="bg-white rounded-2xl p-4 border border-gray-100 shadow-2xs">
          <p class="text-[11px] font-medium text-gray-400">{{ $l('Budget Ceiling & Variance', 'Pagu & Sisa / Selisih') }}</p>
          <p
            class="text-lg font-extrabold font-mono mt-0.5"
            :class="budgetSummaryMetrics.variance !== null && budgetSummaryMetrics.variance < 0 ? 'text-rose-600' : 'text-emerald-700'"
          >
            {{ budgetSummaryMetrics.variance !== null ? formatVarianceRupiah(budgetSummaryMetrics.variance) : '-' }}
          </p>
          <p class="text-[10px] text-gray-500 mt-0.5">
            {{ $l('Cap:', 'Pagu:') }} {{ budgetSummaryMetrics.pagu !== null ? formatRupiah(budgetSummaryMetrics.pagu) : '-' }}
          </p>
        </div>

        <div class="bg-white rounded-2xl p-4 border border-gray-100 shadow-2xs">
          <p class="text-[11px] font-medium text-gray-400">{{ $l('Requester (Maker)', 'Pengaju (Maker)') }}</p>
          <p class="text-sm font-extrabold text-gray-900 mt-1 truncate">{{ trx.maker?.name || '-' }}</p>
          <p class="text-[10px] text-gray-500 mt-0.5">{{ trx.maker?.role_name || '' }} &bull; {{ trx.created_at?.substring(0, 10) }}</p>
        </div>

        <div class="bg-white rounded-2xl p-4 border border-gray-100 shadow-2xs">
          <p class="text-[11px] font-medium text-gray-400">{{ $l('Target Scope', 'Sumber / Target') }}</p>
          <div class="mt-1">
            <span v-if="trx.claim_scope === 'BULKY'" class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-indigo-50 text-indigo-700">
              <Layers class="w-3 h-3" /> {{ $l('BULKY (Vendor)', 'BULKY (Vendor)') }}
            </span>
            <span v-else-if="trx.claim_scope === 'EMPLOYEE'" class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-[#EBF4FC] text-[#0067AC]">
              <Users class="w-3 h-3" /> {{ targetParticipantLabel }}
            </span>
            <span v-else class="text-xs font-bold text-gray-700">{{ trx.claim_scope }}</span>
          </div>
          <p v-if="trx.training_class" class="text-[10px] text-gray-500 mt-1">{{ trx.training_class.class_code }}</p>
        </div>
      </div>

      <!-- PAYMENT TERMIN DETAILS TABLE -->
      <div class="bg-white rounded-3xl p-6 border border-gray-100 shadow-2xs space-y-4">
        <div class="flex items-center justify-between border-b border-gray-100 pb-3">
          <div class="flex items-center gap-2">
            <Wallet class="w-4 h-4 text-[#0067AC]" />
            <h2 class="text-sm font-bold text-gray-900">{{ $l('Payment Termins & Receipt Proof Details', 'Rincian Termin Pembayaran & Bukti Kwitansi') }}</h2>
          </div>
          <span class="text-xs font-mono font-bold text-gray-500">{{ (trx.claim_lines || []).length || 1 }} Termin</span>
        </div>

        <div v-if="Array.isArray(trx.claim_lines) && trx.claim_lines.length > 0" class="overflow-x-auto rounded-2xl border border-gray-100">
          <table class="w-full text-xs text-left border-collapse">
            <thead class="bg-[#F8FAFC] text-gray-600 font-bold border-b border-gray-200">
              <tr>
                <th class="py-3 px-3 w-10 text-center">No</th>
                <th class="py-3 px-3">{{ $l('Budget Component & Stage', 'Komponen & Tahap Termin') }}</th>
                <th class="py-3 px-3">{{ $l('Termin Remarks / Notes', 'Keterangan Termin') }}</th>
                <th class="py-3 px-3 text-right">{{ $l('Budget Cap (Pagu)', 'Pagu Budget') }}</th>
                <th class="py-3 px-3 text-right">{{ $l('Paid Before', 'Dibayar Sblmnya') }}</th>
                <th class="py-3 px-3 text-right">{{ $l('Termin Amount', 'Nominal Termin') }}</th>
                <th class="py-3 px-3 text-right">{{ $l('Balance / Variance', 'Sisa / Selisih') }}</th>
                <th class="py-3 px-3 text-center">{{ $l('Proof File', 'File Bukti') }}</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
              <tr v-for="(cl, idx) in trx.claim_lines" :key="idx" class="hover:bg-gray-50/50">
                <td class="py-3 px-3 text-center font-mono font-bold text-gray-400">{{ idx + 1 }}</td>
                <td class="py-3 px-3">
                  <span v-if="cl.participant_name" class="inline-flex items-center gap-1 mb-0.5 px-2 py-0.5 rounded-md bg-emerald-50 text-emerald-800 font-bold text-[10px]">
                    {{ cl.participant_name }} <span v-if="cl.class_code" class="text-emerald-600 font-mono">({{ cl.class_code }})</span>
                  </span>
                  <span class="font-bold text-gray-900 block">{{ cl.label }}</span>
                  <span class="inline-block mt-0.5 px-2 py-0.5 rounded-full bg-blue-50 text-[#0067AC] font-bold text-[10px]">
                    {{ cl.term_label || 'Pembayaran' }}
                  </span>
                </td>
                <td class="py-3 px-3 text-gray-700 font-medium">{{ cl.notes || trx.description }}</td>
                <td class="py-3 px-3 text-right font-mono text-gray-700">{{ formatRupiah(cl.base_budget) }}</td>
                <td class="py-3 px-3 text-right font-mono text-gray-500">{{ formatRupiah(cl.already_claimed_before) }}</td>
                <td class="py-3 px-3 text-right font-mono font-extrabold text-[#002855]">{{ formatRupiah(cl.claim_amount) }}</td>
                <td class="py-3 px-3 text-right font-mono font-extrabold">
                  <span :class="Number(cl.remaining_after) < 0 ? 'text-rose-600' : 'text-emerald-700'">
                    {{ formatVarianceRupiah(cl.remaining_after) }}
                  </span>
                  <span v-if="Number(cl.remaining_after) < 0" class="block text-[9px] text-rose-600 uppercase">Over Budget</span>
                </td>
                <td class="py-3 px-3 text-center">
                  <button
                    v-if="cl.receipt_file_path || trx.receipt_file_path"
                    type="button"
                    @click="downloadLineReceipt(idx, cl.receipt_file_name)"
                    :disabled="downloadingIdx === idx"
                    class="px-2.5 py-1 rounded-xl bg-emerald-50 hover:bg-emerald-100 text-emerald-700 border border-emerald-200 font-bold text-[11px] inline-flex items-center gap-1 cursor-pointer"
                  >
                    <Download class="w-3 h-3" />
                    <span class="max-w-[110px] truncate">{{ cl.receipt_file_name || $l('Download', 'Unduh') }}</span>
                  </button>
                  <span v-else class="text-gray-400">-</span>
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <div v-else class="p-4 rounded-2xl bg-[#F8FAFC] border border-gray-100 flex items-center justify-between text-xs">
          <div>
            <p class="font-bold text-gray-900">{{ trx.category }} — {{ trx.description }}</p>
            <p class="text-gray-500 mt-0.5">{{ formatRupiah(trx.amount) }}</p>
          </div>
          <button
            v-if="trx.receipt_file_path"
            type="button"
            @click="downloadLineReceipt(null, trx.receipt_file_name)"
            class="px-3 py-1.5 rounded-xl bg-emerald-50 hover:bg-emerald-100 text-emerald-700 border border-emerald-200 font-bold flex items-center gap-1 cursor-pointer"
          >
            <Download class="w-3.5 h-3.5" />
            <span>{{ trx.receipt_file_name || $l('Download Proof', 'Unduh Bukti') }}</span>
          </button>
        </div>
      </div>

      <!-- MULTI-APPROVAL WORKFLOW PANEL -->
      <div class="bg-white rounded-3xl p-6 border border-gray-100 shadow-2xs space-y-5">
        <div class="flex items-center justify-between border-b border-gray-100 pb-3">
          <div class="flex items-center gap-2">
            <ShieldCheck class="w-4 h-4 text-[#0067AC]" />
            <h2 class="text-sm font-bold text-gray-900">{{ $l('Hierarchical Multi-Approval Workflow', 'Alur Multi-Approval Berjenjang') }}</h2>
          </div>
          <span class="text-xs font-semibold text-gray-400">{{ flowSteps.length }} {{ $l('Stages', 'Tahapan') }}</span>
        </div>

        <!-- Stepper Progress -->
        <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-3">
          <div
            v-for="step in flowSteps"
            :key="step.id"
            class="p-4 rounded-2xl border transition-all"
            :class="[
              trx.status === 'APPROVED' || Number(trx.current_step_order) > Number(step.step_order)
                ? 'bg-emerald-50/70 border-emerald-200'
                : Number(trx.current_step_order) === Number(step.step_order) && ['PENDING_APPROVAL', 'REVISED'].includes(trx.status)
                  ? 'bg-[#EBF4FC] border-[#0067AC] ring-2 ring-[#0067AC]/10'
                  : 'bg-gray-50/60 border-gray-200'
            ]"
          >
            <div class="flex items-center justify-between mb-1">
              <span class="text-[10px] font-bold uppercase tracking-wider text-gray-500">
                {{ $l(`Stage ${step.step_order}`, `Tahap ${step.step_order}`) }}
              </span>
              <span
                class="px-2 py-0.5 rounded-full text-[9px] font-bold"
                :class="trx.status === 'APPROVED' || Number(trx.current_step_order) > Number(step.step_order)
                  ? 'bg-emerald-100 text-emerald-700'
                  : Number(trx.current_step_order) === Number(step.step_order) && trx.status === 'PENDING_APPROVAL'
                    ? 'bg-amber-100 text-amber-800'
                    : 'bg-gray-200 text-gray-600'"
              >
                {{
                  trx.status === 'APPROVED' || Number(trx.current_step_order) > Number(step.step_order)
                    ? $l('Approved', 'Disetujui')
                    : Number(trx.current_step_order) === Number(step.step_order)
                      ? $l('Current', 'Aktif')
                      : $l('Waiting', 'Menunggu')
                }}
              </span>
            </div>
            <p class="font-extrabold text-gray-900 text-xs">{{ step.step_name }}</p>
            <p class="text-[11px] text-[#0067AC] font-semibold mt-0.5">{{ step.role_name }}</p>
          </div>
        </div>

        <!-- Dual-Control Self-Approval Warning / Draft Info -->
        <div v-if="trx.status === 'DRAFT'" class="p-3.5 rounded-2xl bg-gray-50 border border-gray-200 text-gray-700 text-xs font-semibold flex items-center justify-between gap-3">
          <span>{{ $l('This transaction is still saved as a Draft and has not been submitted into the Multi-Approval workflow yet.', 'Transaksi ini masih berstatus Draft dan belum diajukan ke alur Multi-Approval.') }}</span>
        </div>

        <div v-else-if="['PENDING_APPROVAL', 'REVISED'].includes(trx.status) && isOwnSubmission" class="p-3.5 rounded-2xl bg-amber-50 border border-amber-200 text-amber-900 text-xs font-semibold flex items-center gap-2">
          <Clock class="w-4 h-4 text-amber-600 shrink-0" />
          <span>{{ $l('Four-Eyes Dual Control: You submitted this transaction and cannot authorize it yourself.', 'Kontrol Ganda Perbankan: Anda adalah pengaju transaksi ini dan dilarang mengotorisasi sendiri.') }}</span>
        </div>

        <!-- Action Box for Authorized Reviewer/Checker/Approver -->
        <div v-if="canApprove" class="p-5 rounded-2xl bg-[#F8FAFC] border border-blue-200 space-y-4">
          <div class="flex items-center justify-between">
            <h3 class="text-xs font-extrabold text-[#002855]">
              {{ $l('Execute Authorization:', 'Eksekusi Keputusan Otorisasi:') }}
              <span class="text-[#0067AC]">{{ currentStep?.step_name || 'Checker' }}</span>
            </h3>
          </div>

          <div class="flex flex-wrap gap-2 text-xs">
            <button
              type="button"
              @click="approvalAction = 'APPROVE'"
              class="px-4 py-2 rounded-xl font-bold border transition flex items-center gap-1.5 cursor-pointer"
              :class="approvalAction === 'APPROVE' ? 'bg-emerald-600 text-white border-emerald-600' : 'bg-white text-gray-700 border-gray-200 hover:bg-emerald-50'"
            >
              <CheckCircle2 class="w-3.5 h-3.5" />
              <span>{{ $l('Approve', 'Setujui') }}</span>
            </button>
            <button
              type="button"
              @click="approvalAction = 'REQUEST_REVISION'"
              class="px-4 py-2 rounded-xl font-bold border transition flex items-center gap-1.5 cursor-pointer"
              :class="approvalAction === 'REQUEST_REVISION' ? 'bg-amber-500 text-slate-950 border-amber-500' : 'bg-white text-gray-700 border-gray-200 hover:bg-amber-50'"
            >
              <RotateCcw class="w-3.5 h-3.5" />
              <span>{{ $l('Request Revision', 'Minta Revisi') }}</span>
            </button>
            <button
              type="button"
              @click="approvalAction = 'REJECT'"
              class="px-4 py-2 rounded-xl font-bold border transition flex items-center gap-1.5 cursor-pointer"
              :class="approvalAction === 'REJECT' ? 'bg-rose-600 text-white border-rose-600' : 'bg-white text-gray-700 border-gray-200 hover:bg-rose-50'"
            >
              <XCircle class="w-3.5 h-3.5" />
              <span>{{ $l('Reject', 'Tolak') }}</span>
            </button>
          </div>

          <div>
            <label class="block text-xs font-bold text-gray-700 mb-1">{{ $l('Authorization Notes', 'Catatan Keputusan') }} *</label>
            <textarea
              v-model="approvalNotes"
              rows="2"
              :placeholder="$l('Enter verification notes for audit trail...', 'Tulis catatan verifikasi bukti/anggaran untuk rekam audit...')"
              class="w-full bg-white rounded-xl px-3.5 py-2.5 text-xs border border-gray-300 focus:border-[#0067AC] focus:outline-none"
            ></textarea>
          </div>

          <div class="flex justify-end">
            <button
              type="button"
              @click="submitWorkflowAction"
              :disabled="submittingApproval"
              class="px-6 py-2.5 rounded-full bg-[#0067AC] hover:bg-[#00528c] text-white font-bold text-xs shadow-xs transition disabled:opacity-50 cursor-pointer"
            >
              {{ submittingApproval ? $l('Processing...', 'Memproses...') : $l('Submit Authorization Decision', 'Simpan Keputusan Otorisasi') }}
            </button>
          </div>
        </div>

        <!-- Audit / Approval History Log -->
        <div v-if="approvalHistories.length > 0" class="space-y-2 pt-2">
          <h3 class="text-xs font-bold text-gray-700">{{ $l('Multi-Approval Audit History', 'Riwayat Keputusan Multi-Approval') }}</h3>
          <div class="divide-y divide-gray-100 rounded-2xl border border-gray-100 overflow-hidden text-xs">
            <div v-for="h in approvalHistories" :key="h.id" class="p-3.5 bg-white flex flex-wrap items-center justify-between gap-2">
              <div>
                <p class="font-bold text-gray-900">
                  {{ h.step_name }}
                  <span
                    class="ml-2 px-2 py-0.5 rounded-full text-[10px] font-bold"
                    :class="h.action === 'APPROVED' ? 'bg-emerald-50 text-emerald-700' : h.action === 'REJECTED' ? 'bg-rose-50 text-rose-700' : 'bg-blue-50 text-[#0067AC]'"
                  >
                    {{ h.action }}
                  </span>
                </p>
                <p class="text-[11px] text-gray-500 mt-0.5">{{ h.approver_name }} ({{ h.role_name }}) &bull; {{ h.action_at?.substring(0, 16)?.replace('T', ' ') }}</p>
                <p v-if="h.notes" class="text-[11px] text-gray-700 italic mt-1">"{{ h.notes }}"</p>
              </div>
              <span v-if="h.approved_amount !== null" class="font-mono font-bold text-gray-800">{{ formatRupiah(h.approved_amount) }}</span>
            </div>
          </div>
        </div>
      </div>
    </template>

    <!-- YES / NO CONFIRMATION MODAL FOR SUBMIT DRAFT -->
    <div v-if="showSubmitConfirmModal && trx" class="fixed inset-0 z-50 flex items-center justify-center p-4">
      <div class="fixed inset-0 bg-slate-950/70 backdrop-blur-xs" @click="showSubmitConfirmModal = false"></div>
      <div class="relative bg-white rounded-3xl max-w-md w-full p-6 shadow-2xl border border-gray-100 z-10 space-y-4">
        <div class="flex items-start gap-3">
          <div class="w-10 h-10 rounded-2xl bg-blue-50 text-[#0067AC] flex items-center justify-center shrink-0">
            <ShieldCheck class="w-5 h-5" />
          </div>
          <div>
            <h3 class="text-base font-extrabold text-gray-900">{{ $l('Send Disposition to Payment Details?', 'Kirim Disposisi ke Detail Pembayaran?') }}</h3>
            <p class="text-xs text-gray-500 mt-1">
              {{ $l(`Send ${trx.trx_number} (${formatRupiah(trx.amount)}) to Payment Details for L&D Approval 1 & Payment Realization?`, `Kirim disposisi ${trx.trx_number} sebesar ${formatRupiah(trx.amount)} ke Detail Pembayaran untuk proses persetujuan?`) }}
            </p>
          </div>
        </div>
        <div class="flex items-center justify-end gap-2.5 pt-3 border-t border-gray-100">
          <button
            type="button"
            @click="showSubmitConfirmModal = false"
            class="px-5 py-2 rounded-full bg-gray-100 hover:bg-gray-200 text-gray-700 font-bold text-xs cursor-pointer"
          >
            {{ $l('No, Cancel', 'Tidak, Batal') }}
          </button>
          <button
            type="button"
            @click="confirmSubmitDraftToApproval"
            class="px-6 py-2 rounded-full bg-[#0067AC] hover:bg-[#00528c] text-white font-extrabold text-xs shadow-sm cursor-pointer"
          >
            {{ $l('Yes, Send Disposisi', 'Ya, Kirim Disposisi') }}
          </button>
        </div>
      </div>
    </div>
  </div>
</template>
