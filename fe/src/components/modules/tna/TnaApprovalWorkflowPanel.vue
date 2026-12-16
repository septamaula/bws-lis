<script setup>
import { ref, computed } from 'vue'
import {
  ShieldCheck,
  CheckCircle2,
  Clock,
  XCircle,
  RotateCcw,
  ArrowRight,
  Send,
  Sparkles,
  FileCheck2,
  UserCheck,
  AlertCircle
} from 'lucide-vue-next'
import apiClient from '@/api/client'
import { useAuthStore } from '@/stores/auth'
import { useI18n } from '@/i18n'

const { l } = useI18n()
const auth = useAuthStore()

const props = defineProps({
  proposal: {
    type: Object,
    required: true
  },
  flowSteps: {
    type: Array,
    default: () => []
  },
  currentStep: {
    type: Object,
    default: null
  },
  canApprove: {
    type: Boolean,
    default: false
  }
})

const emit = defineEmits(['updated'])

const approvalAction = ref('APPROVE')
const approvalNotes = ref('')
const submitting = ref(false)
const feedback = ref({ type: '', text: '' })

const activeStepNumber = computed(() => Number(props.proposal?.current_step_order || 1))
const isFinalApproved = computed(() => props.proposal?.status === 'APPROVED')
const isRejected = computed(() => props.proposal?.status === 'REJECTED')
const isRevised = computed(() => props.proposal?.status === 'REVISED')
const isDraft = computed(() => props.proposal?.status === 'DRAFT')
const isPendingWorkflow = computed(() => ['SUBMITTED', 'CHECKER_REVIEW', 'APPROVER_REVIEW'].includes(props.proposal?.status))

const sortedSteps = computed(() =>
  [...(props.flowSteps || [])].sort((a, b) => Number(a.step_order) - Number(b.step_order))
)

function stepHistory(stepOrder) {
  const histories = Array.isArray(props.proposal?.approval_histories) ? props.proposal.approval_histories : []
  return [...histories]
    .reverse()
    .find(h => Number(h.step_order) === Number(stepOrder) && ['APPROVED', 'REJECTED', 'REVISED'].includes(h.action)) || null
}

function getStepState(step) {
  const order = Number(step.step_order)
  if (isFinalApproved.value) return 'approved'
  if (isPendingWorkflow.value || isRevised.value || isRejected.value) {
    if (order < activeStepNumber.value) return 'approved'
    if (order === activeStepNumber.value) {
      if (isRejected.value) return 'rejected'
      if (isRevised.value) return 'revised'
      return 'active'
    }
  }
  return 'pending'
}

function formatRupiah(num) {
  if (num === null || num === undefined) return 'Rp 0'
  return new Intl.NumberFormat('id-ID', {
    style: 'currency',
    currency: 'IDR',
    maximumFractionDigits: 0
  }).format(Number(num))
}

async function submitWorkflowAction() {
  if (!props.proposal?.id) return
  if (!approvalNotes.value || approvalNotes.value.trim().length < 5) {
    feedback.value = {
      type: 'error',
      text: l('Authorization notes must be at least 5 characters.', 'Catatan otorisasi wajib diisi minimal 5 karakter.')
    }
    return
  }

  submitting.value = true
  feedback.value = { type: '', text: '' }
  try {
    const { data } = await apiClient.post(`/tna/${props.proposal.id}/workflow-action`, {
      decision: approvalAction.value,
      notes: approvalNotes.value.trim(),
      approved_budget: Number(props.proposal.total_budget_approved || props.proposal.total_budget_requested || 0)
    })
    approvalNotes.value = ''
    approvalAction.value = 'APPROVE'
    feedback.value = {
      type: 'success',
      text: data.message || l('Authorization action recorded successfully.', 'Keputusan otorisasi berhasil diproses.')
    }
    emit('updated', data.proposal)
  } catch (err) {
    feedback.value = {
      type: 'error',
      text: err.response?.data?.message || l('Failed to submit authorization decision.', 'Gagal memproses keputusan approval.')
    }
  } finally {
    submitting.value = false
  }
}
</script>

<template>
  <div v-if="proposal" class="bg-white rounded-3xl p-6 border border-gray-200/90 shadow-xs space-y-5">
    <!-- Header Bar -->
    <div class="flex flex-wrap items-center justify-between gap-3 border-b border-gray-100 pb-4">
      <div class="flex items-center gap-3">
        <div class="w-10 h-10 rounded-2xl bg-[#EBF4FC] text-[#0067AC] flex items-center justify-center shrink-0">
          <ShieldCheck class="w-5 h-5" />
        </div>
        <div>
          <h2 class="text-sm font-extrabold text-gray-900">
            {{ l('TNA Multi-Approval Flow', 'Alur Approval Berjenjang TNA') }}
          </h2>
          <p class="text-[11px] text-gray-500">
            {{ l('Sequential verification from Proposer to HCBP, HC Learning Head, and Final Approver.', 'Alur verifikasi berjenjang ke kanan dari Pengusul hingga Disetujui Final.') }}
          </p>
        </div>
      </div>

      <div class="flex flex-wrap items-center gap-2">
        <span
          class="inline-flex items-center gap-1.5 text-[11px] font-bold px-3 py-1 rounded-full"
          :class="isFinalApproved
            ? 'bg-emerald-50 text-emerald-700 border border-emerald-200'
            : isRejected
              ? 'bg-rose-50 text-rose-700 border border-rose-200'
              : isRevised
                ? 'bg-amber-50 text-amber-800 border border-amber-200'
                : 'bg-[#EBF4FC] text-[#0067AC] border border-blue-200'"
        >
          <span
            class="w-1.5 h-1.5 rounded-full"
            :class="isFinalApproved ? 'bg-emerald-500' : isRejected ? 'bg-rose-500' : isRevised ? 'bg-amber-500' : 'bg-[#0067AC] animate-pulse'"
          ></span>
          {{ proposal.approval_status_badge || proposal.status }}
        </span>
        <span v-if="sortedSteps.length > 0" class="text-[11px] font-mono font-bold text-gray-500 px-2.5 py-1 rounded-full bg-gray-50 border border-gray-200">
          {{ isFinalApproved ? sortedSteps.length : activeStepNumber }}/{{ sortedSteps.length }} {{ l('Stages', 'Tahap') }}
        </span>
      </div>
    </div>

    <!-- Feedback Alert -->
    <div
      v-if="feedback.text"
      class="p-3.5 rounded-2xl text-xs font-semibold flex items-center gap-2 border"
      :class="feedback.type === 'error' ? 'bg-rose-50 text-rose-800 border-rose-200' : 'bg-emerald-50 text-emerald-800 border-emerald-200'"
    >
      <AlertCircle v-if="feedback.type === 'error'" class="w-4 h-4 shrink-0" />
      <CheckCircle2 v-else class="w-4 h-4 shrink-0" />
      <span>{{ feedback.text }}</span>
    </div>

    <!-- HORIZONTAL LEFT-TO-RIGHT APPROVAL FLOW STEPPER -->
    <div class="overflow-x-auto pb-2">
      <div class="flex items-stretch gap-2 min-w-[780px]">
        <!-- NODE 0: MAKER / PROPOSER -->
        <div
          class="flex-1 min-w-[155px] p-3.5 rounded-2xl border flex flex-col justify-between transition"
          :class="!isDraft ? 'bg-emerald-50/60 border-emerald-200' : 'bg-[#EBF4FC] border-[#0067AC]'"
        >
          <div>
            <div class="flex items-center justify-between gap-1 mb-1.5">
              <span
                class="text-[9px] font-extrabold uppercase tracking-wider px-2 py-0.5 rounded-full"
                :class="!isDraft ? 'bg-emerald-100 text-emerald-800' : 'bg-[#0067AC] text-white'"
              >
                {{ l('Start', 'Mulai') }}
              </span>
              <UserCheck class="w-3.5 h-3.5" :class="!isDraft ? 'text-emerald-600' : 'text-[#0067AC]'" />
            </div>
            <p class="text-xs font-extrabold text-gray-900 leading-snug">{{ l('Proposer (Maker)', 'Pengusul TNA') }}</p>
            <p class="text-[11px] text-gray-500 mt-0.5 truncate">{{ proposal.proposer?.name || l('HC Training', 'Pengusul') }}</p>
          </div>
          <div class="mt-2.5 pt-2 border-t border-gray-200/70 text-[10px] font-bold flex items-center gap-1" :class="!isDraft ? 'text-emerald-700' : 'text-[#0067AC]'">
            <CheckCircle2 v-if="!isDraft" class="w-3 h-3 shrink-0" />
            <Clock v-else class="w-3 h-3 shrink-0" />
            <span>{{ isDraft ? l('Draft', 'Draft') : l('Submitted', 'Diajukan') }}</span>
          </div>
        </div>

        <!-- SEQUENTIAL WORKFLOW STEPS (KE KANAN) -->
        <template v-for="step in sortedSteps" :key="step.id">
          <div class="flex items-center justify-center shrink-0 px-0.5">
            <div
              class="w-7 h-7 rounded-full flex items-center justify-center border"
              :class="getStepState(step) === 'approved'
                ? 'bg-emerald-50 border-emerald-200 text-emerald-600'
                : getStepState(step) === 'active'
                  ? 'bg-[#EBF4FC] border-blue-200 text-[#0067AC]'
                  : 'bg-gray-50 border-gray-200 text-gray-400'"
            >
              <ArrowRight class="w-3.5 h-3.5" />
            </div>
          </div>

          <div
            class="flex-1 min-w-[185px] p-3.5 rounded-2xl border flex flex-col justify-between transition"
            :class="{
              'bg-emerald-50/60 border-emerald-200': getStepState(step) === 'approved',
              'bg-[#EBF4FC] border-[#0067AC] ring-2 ring-[#0067AC]/15': getStepState(step) === 'active',
              'bg-amber-50/70 border-amber-300 ring-2 ring-amber-200/50': getStepState(step) === 'revised',
              'bg-rose-50/70 border-rose-300': getStepState(step) === 'rejected',
              'bg-gray-50/60 border-gray-200 opacity-75': getStepState(step) === 'pending'
            }"
          >
            <div>
              <div class="flex items-center justify-between gap-1 mb-1.5">
                <span
                  class="text-[9px] font-extrabold uppercase tracking-wider px-2 py-0.5 rounded-full"
                  :class="{
                    'bg-emerald-100 text-emerald-800': getStepState(step) === 'approved',
                    'bg-[#0067AC] text-white': getStepState(step) === 'active',
                    'bg-amber-200 text-amber-900': getStepState(step) === 'revised',
                    'bg-rose-200 text-rose-900': getStepState(step) === 'rejected',
                    'bg-gray-200 text-gray-600': getStepState(step) === 'pending'
                  }"
                >
                  {{ l('Stage', 'Tahap') }} {{ step.step_order }}
                </span>
                <span class="text-[10px] font-medium text-gray-400">SLA {{ step.sla_days }}d</span>
              </div>
              <p class="text-xs font-extrabold text-gray-900 leading-snug">{{ step.step_name }}</p>
              <p class="text-[11px] text-[#002855]/80 font-semibold mt-0.5">{{ step.role_name }}</p>
            </div>

            <div class="mt-2.5 pt-2 border-t border-gray-200/70 flex items-center gap-1 text-[10px] font-bold">
              <template v-if="getStepState(step) === 'approved'">
                <CheckCircle2 class="w-3.5 h-3.5 text-emerald-600 shrink-0" />
                <span class="text-emerald-700 truncate">
                  {{ stepHistory(step.step_order)?.approver_name || l('Approved', 'Disetujui') }}
                </span>
              </template>
              <template v-else-if="getStepState(step) === 'active'">
                <Clock class="w-3.5 h-3.5 text-[#0067AC] animate-spin shrink-0" />
                <span class="text-[#0067AC]">{{ l('Awaiting Approval', 'Menunggu Otorisasi') }}</span>
              </template>
              <template v-else-if="getStepState(step) === 'revised'">
                <RotateCcw class="w-3.5 h-3.5 text-amber-700 shrink-0" />
                <span class="text-amber-800">{{ l('Needs Revision', 'Perlu Revisi') }}</span>
              </template>
              <template v-else-if="getStepState(step) === 'rejected'">
                <XCircle class="w-3.5 h-3.5 text-rose-600 shrink-0" />
                <span class="text-rose-700">{{ l('Rejected', 'Ditolak') }}</span>
              </template>
              <template v-else>
                <Clock class="w-3.5 h-3.5 text-gray-400 shrink-0" />
                <span class="text-gray-400">{{ l('Upcoming Stage', 'Menunggu Giliran') }}</span>
              </template>
            </div>
          </div>
        </template>

        <!-- ARROW TO FINAL APPROVED -->
        <div class="flex items-center justify-center shrink-0 px-0.5">
          <div
            class="w-7 h-7 rounded-full flex items-center justify-center border"
            :class="isFinalApproved ? 'bg-emerald-50 border-emerald-200 text-emerald-600' : 'bg-gray-50 border-gray-200 text-gray-400'"
          >
            <ArrowRight class="w-3.5 h-3.5" />
          </div>
        </div>

        <!-- FINAL NODE: FINAL APPROVED -->
        <div
          class="flex-1 min-w-[155px] p-3.5 rounded-2xl border flex flex-col justify-between transition"
          :class="isFinalApproved ? 'bg-emerald-600 text-white border-emerald-600 shadow-sm' : 'bg-gray-50/60 border-gray-200 opacity-70'"
        >
          <div>
            <div class="flex items-center justify-between gap-1 mb-1.5">
              <span
                class="text-[9px] font-extrabold uppercase tracking-wider px-2 py-0.5 rounded-full"
                :class="isFinalApproved ? 'bg-white/20 text-white' : 'bg-gray-200 text-gray-600'"
              >
                {{ l('Final', 'Selesai') }}
              </span>
              <FileCheck2 class="w-3.5 h-3.5" :class="isFinalApproved ? 'text-white' : 'text-gray-400'" />
            </div>
            <p class="text-xs font-extrabold leading-snug" :class="isFinalApproved ? 'text-white' : 'text-gray-900'">
              {{ l('Approved & Open', 'Disetujui Final') }}
            </p>
            <p class="text-[11px] mt-0.5" :class="isFinalApproved ? 'text-emerald-100' : 'text-gray-500'">
              {{ l('Budget Transfer Ready', 'Siap Transfer & Program') }}
            </p>
          </div>
          <div class="mt-2.5 pt-2 text-[10px] font-bold flex items-center gap-1" :class="isFinalApproved ? 'border-t border-white/20 text-white' : 'border-t border-gray-200/70 text-gray-400'">
            <CheckCircle2 v-if="isFinalApproved" class="w-3.5 h-3.5 shrink-0" />
            <Clock v-else class="w-3.5 h-3.5 shrink-0" />
            <span>{{ isFinalApproved && proposal.approved_at ? String(proposal.approved_at).substring(0, 10) : l('Pending Final', 'Menunggu Final') }}</span>
          </div>
        </div>
      </div>
    </div>

    <!-- CONTEXTUAL APPROVAL ACTION PANEL -->
    <div
      v-if="canApprove && isPendingWorkflow"
      class="p-5 rounded-2xl bg-gradient-to-r from-[#002855]/5 via-[#0067AC]/5 to-[#00A0E9]/5 border border-[#0067AC]/30 space-y-4"
    >
      <div class="flex flex-wrap items-center justify-between gap-2">
        <div class="flex items-center gap-2 text-[#002855]">
          <Sparkles class="w-4 h-4 text-[#0067AC]" />
          <span class="font-extrabold text-xs sm:text-sm">
            {{ l('Your Authorization Action', 'Tindakan Approval Anda') }} — {{ currentStep?.step_name || `Tahap ${activeStepNumber}` }}
          </span>
        </div>
        <span class="text-[11px] font-bold px-2.5 py-0.5 rounded-full bg-[#0067AC] text-white">
          {{ auth.user?.role_name }}
        </span>
      </div>

      <div class="grid grid-cols-1 sm:grid-cols-3 gap-2.5">
        <button
          type="button"
          @click="approvalAction = 'APPROVE'"
          class="p-2.5 rounded-xl border text-xs font-bold flex items-center justify-center gap-2 transition cursor-pointer"
          :class="approvalAction === 'APPROVE' ? 'bg-emerald-600 text-white border-emerald-600 shadow-xs' : 'bg-white text-gray-700 border-gray-200 hover:bg-emerald-50'"
        >
          <CheckCircle2 class="w-4 h-4" />
          <span>{{ l('Approve Stage', 'Setujui Tahap Ini') }}</span>
        </button>

        <button
          type="button"
          @click="approvalAction = 'REQUEST_REVISION'"
          class="p-2.5 rounded-xl border text-xs font-bold flex items-center justify-center gap-2 transition cursor-pointer"
          :class="approvalAction === 'REQUEST_REVISION' ? 'bg-amber-500 text-white border-amber-500 shadow-xs' : 'bg-white text-gray-700 border-gray-200 hover:bg-amber-50'"
        >
          <RotateCcw class="w-4 h-4" />
          <span>{{ l('Request Revision', 'Minta Revisi') }}</span>
        </button>

        <button
          type="button"
          @click="approvalAction = 'REJECT'"
          class="p-2.5 rounded-xl border text-xs font-bold flex items-center justify-center gap-2 transition cursor-pointer"
          :class="approvalAction === 'REJECT' ? 'bg-rose-600 text-white border-rose-600 shadow-xs' : 'bg-white text-gray-700 border-gray-200 hover:bg-rose-50'"
        >
          <XCircle class="w-4 h-4" />
          <span>{{ l('Reject TNA', 'Tolak TNA') }}</span>
        </button>
      </div>

      <div class="space-y-1 text-xs">
        <label class="font-bold text-gray-700">
          {{ l('Authorization Notes / Comments *', 'Catatan Otorisasi / Komentar *') }}
          <span class="text-[10px] font-normal text-gray-400">({{ l('min. 5 characters', 'min. 5 karakter') }})</span>
        </label>
        <textarea
          v-model="approvalNotes"
          rows="2"
          class="w-full bg-white rounded-xl p-3 text-xs text-gray-900 border border-gray-200 focus:border-[#0067AC] focus:outline-none transition"
          :placeholder="$l('Enter review or approval justification...', 'Masukkan catatan tinjauan atau justifikasi approval...')"
        ></textarea>
      </div>

      <div class="flex items-center justify-end">
        <button
          type="button"
          @click="submitWorkflowAction"
          :disabled="submitting"
          class="px-6 py-2.5 rounded-full text-white font-bold text-xs shadow-sm transition flex items-center gap-2 cursor-pointer disabled:opacity-50"
          :class="approvalAction === 'APPROVE' ? 'bg-emerald-600 hover:bg-emerald-700' : approvalAction === 'REJECT' ? 'bg-rose-600 hover:bg-rose-700' : 'bg-amber-600 hover:bg-amber-700'"
        >
          <Send class="w-3.5 h-3.5" />
          <span>
            {{ submitting
              ? l('Processing...', 'Memproses...')
              : approvalAction === 'APPROVE'
                ? l('Confirm Approve', 'Kirim Persetujuan (Approve)')
                : approvalAction === 'REJECT'
                  ? l('Confirm Reject', 'Kirim Penolakan (Reject)')
                  : l('Send Revision Request', 'Kirim Permintaan Revisi') }}
          </span>
        </button>
      </div>
    </div>

    <!-- APPROVAL HISTORY TABLE -->
    <div v-if="Array.isArray(proposal.approval_histories) && proposal.approval_histories.length > 0" class="pt-2 border-t border-gray-100 space-y-2">
      <span class="text-xs font-bold text-gray-700 block">{{ l('Approval History Log:', 'Riwayat Log Approval:') }}</span>
      <div class="overflow-x-auto rounded-2xl border border-gray-100">
        <table class="w-full text-xs text-left border-collapse">
          <thead class="bg-[#F8FAFC] text-[10px] text-gray-500 font-bold uppercase border-b border-gray-100">
            <tr>
              <th class="py-2 px-3 whitespace-nowrap">{{ l('Time', 'Waktu') }}</th>
              <th class="py-2 px-3">{{ l('Stage', 'Tahapan') }}</th>
              <th class="py-2 px-3 whitespace-nowrap">{{ l('Official', 'Pejabat') }}</th>
              <th class="py-2 px-3 text-center whitespace-nowrap">{{ l('Action', 'Keputusan') }}</th>
              <th class="py-2 px-3 text-right whitespace-nowrap">{{ l('Budget', 'Nominal') }}</th>
              <th class="py-2 px-3">{{ l('Notes', 'Catatan') }}</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-gray-100">
            <tr v-for="h in proposal.approval_histories" :key="h.id" class="hover:bg-gray-50/50">
              <td class="py-2 px-3 font-mono text-[11px] text-gray-500 whitespace-nowrap">{{ h.action_at ? h.action_at.substring(0, 16).replace('T', ' ') : '-' }}</td>
              <td class="py-2 px-3 font-semibold text-gray-800">{{ h.step_name }}</td>
              <td class="py-2 px-3 whitespace-nowrap">
                <span class="font-bold text-gray-900">{{ h.approver_name }}</span>
                <span class="text-[10px] text-gray-400 block">{{ h.role_name }}</span>
              </td>
              <td class="py-2 px-3 text-center whitespace-nowrap">
                <span
                  class="px-2 py-0.5 rounded-full text-[10px] font-bold"
                  :class="h.action === 'APPROVED' ? 'bg-emerald-100 text-emerald-800' : h.action === 'REJECTED' ? 'bg-rose-100 text-rose-800' : h.action === 'REVISED' ? 'bg-amber-100 text-amber-800' : 'bg-blue-100 text-blue-800'"
                >
                  {{ h.action }}
                </span>
              </td>
              <td class="py-2 px-3 text-right font-mono font-bold text-gray-800 whitespace-nowrap">
                {{ h.approved_amount !== null && h.approved_amount !== undefined ? formatRupiah(h.approved_amount) : '-' }}
              </td>
              <td class="py-2 px-3 text-gray-600 italic">{{ h.notes || '-' }}</td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</template>
