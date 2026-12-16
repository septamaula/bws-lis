<script setup>
import { ref, computed, onMounted, watch } from 'vue'
import * as XLSX from 'xlsx'
import {
  FileCheck2,
  CheckCircle2,
  XCircle,
  RotateCcw,
  Printer,
  FileSpreadsheet,
  Eye,
  Banknote,
  AlertTriangle,
  RefreshCw,
  ArrowLeft,
  ShieldCheck
} from 'lucide-vue-next'
import apiClient from '@/api/client'
import { useAuthStore } from '@/stores/auth'
import SubpageHeader from '@/components/SubpageHeader.vue'
import { useI18n } from '@/i18n'

const { l } = useI18n()
const auth = useAuthStore()
const canApproveFinal = computed(() => auth.hasPermission('approvals/payment_final') || auth.hasPermission('transaction/checker_approve'))

const props = defineProps({
  initialFormId: {
    type: [Number, String],
    default: null
  }
})

const emit = defineEmits(['back', 'open-payment-details', 'refresh-list', 'update:selectedFormId'])

const loading = ref(false)
const processing = ref(false)
const forms = ref([])
const stats = ref({
  total_count: 0,
  submitted_count: 0,
  approved_final_count: 0,
  total_amount: 0,
  approved_amount: 0
})

const activeFormPayload = ref(null)
const feedbackMsg = ref('')
const errorMsg = ref('')
const approvalNotes = ref('')

// Editable Remuneration names when Kadiv does Final Approval
const remunForm = ref({
  remuneration_staff_name: 'Cyntia Miranda',
  remuneration_unit_head_name: 'Nur Shaadiqawati',
  remuneration_dept_head_name: 'Vary Chandra'
})

function formatRupiah(num) {
  return new Intl.NumberFormat('id-ID', {
    style: 'currency',
    currency: 'IDR',
    maximumFractionDigits: 0
  }).format(Number(num || 0))
}

function formatAccounting(num) {
  const n = Number(num || 0)
  if (n <= 0) return '-'
  return new Intl.NumberFormat('id-ID', { maximumFractionDigits: 0 }).format(n)
}

function formatLongDate(dateStr) {
  if (!dateStr) return '-'
  const d = new Date(dateStr)
  return d.toLocaleDateString('en-US', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' })
}

function pfStatusBadge(st) {
  if (st === 'SUBMITTED') return 'bg-amber-50 text-amber-800 border-amber-200'
  if (st === 'APPROVED_FINAL') return 'bg-emerald-50 text-emerald-800 border-emerald-200'
  if (st === 'DISBURSED') return 'bg-teal-50 text-teal-800 border-teal-200'
  if (st === 'REVISED') return 'bg-orange-50 text-orange-800 border-orange-200'
  if (st === 'REJECTED') return 'bg-rose-50 text-rose-700 border-rose-200'
  return 'bg-gray-100 text-gray-700 border-gray-200'
}

async function fetchForms() {
  loading.value = true
  errorMsg.value = ''
  try {
    const { data } = await apiClient.get('/payment-forms')
    forms.value = data.forms || []
    if (data.stats) stats.value = data.stats
  } catch (err) {
    errorMsg.value = err.response?.data?.message || l('Failed to load payment forms.', 'Gagal memuat daftar Payment Form.')
  } finally {
    loading.value = false
  }
}

async function openFormDetail(id) {
  if (!id) {
    activeFormPayload.value = null
    return
  }
  loading.value = true
  errorMsg.value = ''
  feedbackMsg.value = ''
  try {
    const { data } = await apiClient.get(`/payment-forms/${id}`)
    activeFormPayload.value = data
    if (data.form) {
      remunForm.value = {
        remuneration_staff_name: data.form.remuneration_staff_name || 'Cyntia Miranda',
        remuneration_unit_head_name: data.form.remuneration_unit_head_name || 'Nur Shaadiqawati',
        remuneration_dept_head_name: data.form.remuneration_dept_head_name || 'Vary Chandra'
      }
    }
    emit('update:selectedFormId', id)
  } catch (err) {
    errorMsg.value = err.response?.data?.message || l('Failed to open Payment Form.', 'Gagal membuka Payment Form.')
  } finally {
    loading.value = false
  }
}

watch(() => props.initialFormId, (val) => {
  if (val) {
    openFormDetail(val)
  }
}, { immediate: true })

onMounted(() => {
  fetchForms()
})

function closeDetailView() {
  activeFormPayload.value = null
  emit('update:selectedFormId', null)
  fetchForms()
}

async function handleFinalDecision(decision) {
  const form = activeFormPayload.value?.form
  if (!form) return
  const msgMap = {
    APPROVE: l(`Approve Final Payment Realization ${form.form_number} (Kadiv Approval)?`, `Setujui FINAL Realisasi Pembayaran ${form.form_number} (Approval Kadiv)?`),
    DISBURSE: l(`Mark Payment Realization ${form.form_number} as Disbursed?`, `Tandai Realisasi Pembayaran ${form.form_number} sudah Cair (Disbursed)?`),
    REVISED: l(`Return items in ${form.form_number} back to Payment Details for revision?`, `Kembalikan item pada ${form.form_number} ke Detail Pembayaran untuk revisi?`),
    REJECT: l(`Reject Payment Realization ${form.form_number}?`, `Tolak Realisasi Pembayaran ${form.form_number}?`)
  }
  if (!window.confirm(msgMap[decision] || 'Confirm?')) return

  processing.value = true
  errorMsg.value = ''
  feedbackMsg.value = ''
  try {
    const { data } = await apiClient.post(`/payment-forms/${form.id}/final-approve`, {
      decision,
      notes: approvalNotes.value || null,
      ...remunForm.value
    })
    activeFormPayload.value = {
      form: data.form,
      component_columns: data.component_columns,
      summary_rows: data.summary_rows,
      column_totals: data.column_totals,
      grand_total: data.grand_total,
      details: data.details
    }
    feedbackMsg.value = data.message
    approvalNotes.value = ''
    await fetchForms()
    emit('refresh-list')
  } catch (err) {
    errorMsg.value = err.response?.data?.message || l('Failed to process final decision.', 'Gagal memproses keputusan approval final.')
  } finally {
    processing.value = false
  }
}

function exportTwoSheetExcel() {
  const payload = activeFormPayload.value
  if (!payload?.form) return
  const form = payload.form
  const cols = payload.component_columns || {}
  const colKeys = Object.keys(cols)
  const colHeaders = Object.values(cols)

  const pfSheet = [
    ['PAYMENT FORM'],
    ['Learning & Development Division'],
    [],
    ['Day/Date', ':', formatLongDate(form.form_date)],
    ['Form Number', ':', form.form_number],
    [],
    ['Summary', '', '', 'Detail'],
    ['No', 'Program', 'Amount', ...colHeaders],
    ['', 'Total', Number(payload.grand_total || 0), ...colKeys.map(k => Number(payload.column_totals?.[k] || 0))],
    ...(payload.summary_rows || []).map(row => [
      row.no,
      `${row.program_code ? row.program_code + ' — ' : ''}${row.program_name}`,
      Number(row.amount || 0),
      ...colKeys.map(k => Number(row.components?.[k] || 0))
    ]),
    [],
    ['Authorization Sign-off'],
    ['L&D Approver', form.approver_name || 'Rachma Annisanty Taher', form.approver_title || 'Learning & Development Division Head'],
    ['L&D Checker', form.checker_name || 'Stefanus P. Belmin', form.checker_title || 'Alt. Training Operations Department Head'],
    ['L&D Maker', form.maker_name || 'Salma Jaani Balqis', form.maker_title || 'Training Operations Team Member'],
    ['Remuneration Dept Head', form.remuneration_dept_head_name || 'Vary Chandra', 'Remuneration Department Head'],
    ['Compensation Unit Head', form.remuneration_unit_head_name || 'Nur Shaadiqawati', 'Compensation Unit Head'],
    ['Compensation Staff', form.remuneration_staff_name || 'Cyntia Miranda', 'Compensation Staff']
  ]

  const cfSheet = [
    ['Payment Detail', '', 'Memo Payment Learning & Development Division'],
    [],
    [
      'No', 'Payment ID', 'PIC', 'Date', 'CLS ID', 'Program ID', 'Program Name', 'Category',
      'Amount', 'NIK/Acc No', 'Acc Name', 'Remarks', 'Harga Dasar', 'Ppn', 'Pph', 'Total Transfer', 'Payment Code', 'Check', 'Status'
    ],
    ...(payload.details || []).map(d => [
      d.detail_number,
      form.form_number,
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
  XLSX.utils.book_append_sheet(wb, XLSX.utils.aoa_to_sheet(pfSheet), 'PF')
  XLSX.utils.book_append_sheet(wb, XLSX.utils.aoa_to_sheet(cfSheet), 'CF')
  XLSX.writeFile(wb, `${form.form_number}_Payment_Form.xlsx`)
}

function printSheet() {
  window.print()
}
</script>

<template>
  <div class="space-y-5">
    <!-- DETAIL PAYMENT FORM (LAMPIRAN 4, 5, 6) -->
    <template v-if="activeFormPayload?.form">
      <div class="flex flex-wrap items-center justify-between gap-3 print:hidden">
        <button type="button" @click="closeDetailView" class="px-4 py-2 rounded-full bg-gray-100 hover:bg-gray-200 text-gray-800 text-xs font-bold flex items-center gap-1.5 cursor-pointer">
          <ArrowLeft class="w-4 h-4" />
          <span>{{ $l('Back to Payment Realization List', 'Kembali ke Daftar Realisasi Pembayaran') }}</span>
        </button>

        <div class="flex flex-wrap items-center gap-2">
          <button type="button" @click="printSheet" class="px-3.5 py-2 rounded-xl bg-gray-100 hover:bg-gray-200 text-gray-800 text-xs font-bold flex items-center gap-1.5 cursor-pointer">
            <Printer class="w-3.5 h-3.5" />
            <span>{{ $l('Print PDF', 'Cetak Form') }}</span>
          </button>
          <button type="button" @click="exportTwoSheetExcel" class="px-4 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold flex items-center gap-1.5 cursor-pointer">
            <FileSpreadsheet class="w-3.5 h-3.5" />
            <span>{{ $l('Export 2-Sheet Excel', 'Export Excel 2-Sheet') }}</span>
          </button>
        </div>
      </div>

      <div v-if="feedbackMsg" class="p-3.5 rounded-2xl bg-emerald-50 border border-emerald-200 text-emerald-800 text-xs font-bold flex items-center gap-2">
        <CheckCircle2 class="w-4 h-4 text-emerald-600 shrink-0" />
        <span>{{ feedbackMsg }}</span>
      </div>
      <div v-if="errorMsg" class="p-3.5 rounded-2xl bg-rose-50 border border-rose-200 text-rose-800 text-xs font-bold flex items-center gap-2">
        <AlertTriangle class="w-4 h-4 text-rose-600 shrink-0" />
        <span>{{ errorMsg }}</span>
      </div>

      <!-- OFFICIAL PAYMENT FORM EXECUTIVE SHEET -->
      <div class="bg-white rounded-3xl p-6 border border-gray-200 shadow-2xs space-y-6">
        <!-- Top Header + Dual Authorization Blocks -->
        <div class="grid grid-cols-1 xl:grid-cols-12 gap-6 border-b-2 border-gray-900 pb-5">
          <div class="xl:col-span-5 flex flex-col justify-between">
            <div>
              <div class="inline-flex items-center gap-2 mb-2 print:hidden">
                <span class="px-2.5 py-0.5 rounded-full border text-[10px] font-extrabold" :class="pfStatusBadge(activeFormPayload.form.status)">
                  {{ activeFormPayload.form.status }}
                </span>
              </div>
              <h2 class="text-2xl font-black tracking-tight text-gray-900">PAYMENT FORM</h2>
              <p class="text-sm font-bold underline text-gray-700">Learning &amp; Development Division</p>
            </div>

            <div class="mt-6 space-y-1 text-xs">
              <div class="grid grid-cols-12">
                <span class="col-span-4 font-bold text-gray-600">Day/Date</span>
                <span class="col-span-8 font-bold text-gray-900">: {{ formatLongDate(activeFormPayload.form.form_date) }}</span>
              </div>
              <div class="grid grid-cols-12">
                <span class="col-span-4 font-bold text-gray-600">Form Number</span>
                <span class="col-span-8 font-mono font-extrabold text-[#002855]">: {{ activeFormPayload.form.form_number }}</span>
              </div>
            </div>
          </div>

          <!-- Dual Sign-Off Boxes (Matching Lampiran 4 & 6) -->
          <div class="xl:col-span-7 space-y-3 text-[11px]">
            <!-- Box 1: Learning & Development Division -->
            <table class="w-full border-collapse border border-gray-800 text-center">
              <thead>
                <tr class="bg-gray-200 font-bold text-gray-900">
                  <th colspan="3" class="border border-gray-800 py-1">Learning &amp; Development Division</th>
                </tr>
                <tr class="bg-gray-100 font-semibold text-gray-800">
                  <th class="border border-gray-800 py-0.5 w-1/3">Approver,</th>
                  <th class="border border-gray-800 py-0.5 w-1/3">Checker,</th>
                  <th class="border border-gray-800 py-0.5 w-1/3">Maker,</th>
                </tr>
              </thead>
              <tbody>
                <tr>
                  <td class="border border-gray-800 pt-7 pb-2 px-2">
                    <span v-if="activeFormPayload.form.approved_at" class="inline-block px-2 py-0.5 mb-1 rounded bg-emerald-100 text-emerald-800 text-[9px] font-bold">
                      SIGNED {{ String(activeFormPayload.form.approved_at).slice(0, 10) }}
                    </span>
                    <div class="font-extrabold underline text-gray-900">{{ activeFormPayload.form.approver_name || 'Rachma Annisanty Taher' }}</div>
                    <div class="text-[10px] text-gray-600">{{ activeFormPayload.form.approver_title || 'Learning & Development Division Head' }}</div>
                  </td>
                  <td class="border border-gray-800 pt-7 pb-2 px-2">
                    <span v-if="activeFormPayload.form.checked_at" class="inline-block px-2 py-0.5 mb-1 rounded bg-blue-100 text-[#0067AC] text-[9px] font-bold">
                      VALIDATED L&amp;D
                    </span>
                    <div class="font-extrabold underline text-gray-900">{{ activeFormPayload.form.checker_name || 'Stefanus P. Belmin' }}</div>
                    <div class="text-[10px] text-gray-600">{{ activeFormPayload.form.checker_title || 'Alt. Training Operations Department Head' }}</div>
                  </td>
                  <td class="border border-gray-800 pt-7 pb-2 px-2">
                    <span class="inline-block px-2 py-0.5 mb-1 rounded bg-gray-100 text-gray-700 text-[9px] font-bold">SUBMITTED</span>
                    <div class="font-extrabold underline text-gray-900">{{ activeFormPayload.form.maker_name || 'Salma Jaani Balqis' }}</div>
                    <div class="text-[10px] text-gray-600">{{ activeFormPayload.form.maker_title || 'Training Operations Team Member' }}</div>
                  </td>
                </tr>
              </tbody>
            </table>

            <!-- Box 2: Remuneration Department -->
            <table class="w-full border-collapse border border-gray-800 text-center">
              <thead>
                <tr class="bg-gray-200 font-bold text-gray-900">
                  <th colspan="3" class="border border-gray-800 py-1">Remuneration Department</th>
                </tr>
                <tr class="bg-gray-100 font-semibold text-gray-800">
                  <th colspan="3" class="border border-gray-800 py-0.5">Checker,</th>
                </tr>
              </thead>
              <tbody>
                <tr>
                  <td class="border border-gray-800 pt-7 pb-2 px-2 w-1/3">
                    <div class="font-extrabold underline text-gray-900">{{ activeFormPayload.form.remuneration_dept_head_name || remunForm.remuneration_dept_head_name }}</div>
                    <div class="text-[10px] text-gray-600">Remuneration Department Head</div>
                  </td>
                  <td class="border border-gray-800 pt-7 pb-2 px-2 w-1/3">
                    <div class="font-extrabold underline text-gray-900">{{ activeFormPayload.form.remuneration_unit_head_name || remunForm.remuneration_unit_head_name }}</div>
                    <div class="text-[10px] text-gray-600">Compensation Unit Head</div>
                  </td>
                  <td class="border border-gray-800 pt-7 pb-2 px-2 w-1/3">
                    <div class="font-extrabold underline text-gray-900">{{ activeFormPayload.form.remuneration_staff_name || remunForm.remuneration_staff_name }}</div>
                    <div class="text-[10px] text-gray-600">Compensation Staff</div>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>

        <!-- Summary + Detail 10-Component Rekap Matrix (Lampiran 5) -->
        <div class="space-y-2">
          <div class="flex items-center justify-between text-xs font-extrabold text-gray-900">
            <span>Summary &amp; Detail by Component</span>
            <span class="font-mono text-[#002855]">Grand Total: {{ formatRupiah(activeFormPayload.grand_total) }}</span>
          </div>
          <div class="overflow-x-auto border border-gray-300 rounded-xl">
            <table class="w-full text-[11px] border-collapse">
              <thead>
                <tr class="bg-[#7A004B] text-white font-bold">
                  <th class="border border-[#60003b] px-2.5 py-2.5 text-center w-12">No</th>
                  <th class="border border-[#60003b] px-3 py-2.5 text-left min-w-[220px]">Program</th>
                  <th class="border border-[#60003b] px-3 py-2.5 text-right min-w-[110px]">Amount</th>
                  <th
                    v-for="(colLabel, colKey) in activeFormPayload.component_columns"
                    :key="colKey"
                    class="border border-[#60003b] px-2.5 py-2.5 text-right min-w-[95px]"
                  >
                    {{ colLabel }}
                  </th>
                </tr>
              </thead>
              <tbody>
                <tr class="bg-gray-200 font-extrabold text-gray-900">
                  <td class="border border-gray-300 px-2.5 py-2 text-center">-</td>
                  <td class="border border-gray-300 px-3 py-2 text-center">Total</td>
                  <td class="border border-gray-300 px-3 py-2 text-right font-mono">{{ formatAccounting(activeFormPayload.grand_total) }}</td>
                  <td
                    v-for="(_, colKey) in activeFormPayload.component_columns"
                    :key="colKey"
                    class="border border-gray-300 px-2.5 py-2 text-right font-mono"
                  >
                    {{ formatAccounting(activeFormPayload.column_totals?.[colKey]) }}
                  </td>
                </tr>
                <tr
                  v-for="row in activeFormPayload.summary_rows"
                  :key="row.no"
                  class="hover:bg-blue-50/40"
                >
                  <td class="border border-gray-200 px-2.5 py-2 text-center font-mono font-bold">{{ row.no }}</td>
                  <td class="border border-gray-200 px-3 py-2 font-semibold text-gray-900">
                    <span v-if="row.program_code" class="font-mono text-[#0067AC] mr-1">{{ row.program_code }}</span>
                    <span>{{ row.program_name }}</span>
                  </td>
                  <td class="border border-gray-200 px-3 py-2 text-right font-mono font-bold text-gray-900">{{ formatAccounting(row.amount) }}</td>
                  <td
                    v-for="(_, colKey) in activeFormPayload.component_columns"
                    :key="colKey"
                    class="border border-gray-200 px-2.5 py-2 text-right font-mono text-gray-700"
                  >
                    {{ formatAccounting(row.components?.[colKey]) }}
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>

        <!-- Included Granular Items (Tab CF Reference) -->
        <div class="space-y-2 pt-2">
          <div class="flex items-center justify-between text-xs font-extrabold text-[#002855]">
            <span>{{ $l(`Included Validated Payment Detail Items (${(activeFormPayload.details || []).length} rows)`, `Daftar Rincian Item Pembayaran Terlampir (${(activeFormPayload.details || []).length} baris)`) }}</span>
          </div>
          <div class="overflow-x-auto border border-gray-200 rounded-xl">
            <table class="w-full text-[11px] whitespace-nowrap">
              <thead class="bg-gray-100 text-gray-800 font-bold">
                <tr>
                  <th class="px-2.5 py-2 text-left">No</th>
                  <th class="px-2.5 py-2 text-left">PIC</th>
                  <th class="px-2.5 py-2 text-left">Date</th>
                  <th class="px-2.5 py-2 text-left">CLS ID</th>
                  <th class="px-2.5 py-2 text-left">Category</th>
                  <th class="px-2.5 py-2 text-left">NIK / Acc No</th>
                  <th class="px-2.5 py-2 text-left">Acc Name</th>
                  <th class="px-2.5 py-2 text-right">DPP</th>
                  <th class="px-2.5 py-2 text-right">PPN</th>
                  <th class="px-2.5 py-2 text-right">PPh</th>
                  <th class="px-2.5 py-2 text-right">Total Transfer</th>
                  <th class="px-2.5 py-2 text-left">Payment Code</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-gray-100">
                <tr v-for="d in activeFormPayload.details" :key="d.id">
                  <td class="px-2.5 py-1.5 font-mono font-bold">{{ d.detail_number }}</td>
                  <td class="px-2.5 py-1.5">{{ d.pic_name }}</td>
                  <td class="px-2.5 py-1.5 font-mono">{{ d.transaction_date ? String(d.transaction_date).slice(0, 10) : '-' }}</td>
                  <td class="px-2.5 py-1.5 font-mono text-[#0067AC]">{{ d.cls_code }}</td>
                  <td class="px-2.5 py-1.5 font-bold">{{ d.category }}</td>
                  <td class="px-2.5 py-1.5 font-mono">{{ d.nik_or_acc_no }}</td>
                  <td class="px-2.5 py-1.5">{{ d.acc_name }}</td>
                  <td class="px-2.5 py-1.5 text-right font-mono">{{ formatRupiah(d.dpp_amount) }}</td>
                  <td class="px-2.5 py-1.5 text-right font-mono">{{ formatRupiah(d.ppn_amount) }}</td>
                  <td class="px-2.5 py-1.5 text-right font-mono">{{ formatRupiah(d.pph_amount) }}</td>
                  <td class="px-2.5 py-1.5 text-right font-mono font-extrabold text-[#002855]">{{ formatRupiah(d.total_transfer) }}</td>
                  <td class="px-2.5 py-1.5 font-mono">{{ d.payment_code || '-' }}</td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>

        <!-- Kadiv Final Approval Action Panel -->
        <div
          v-if="canApproveFinal && ['DRAFT', 'SUBMITTED', 'APPROVED_FINAL'].includes(activeFormPayload.form.status)"
          class="p-4 rounded-2xl bg-[#F8FAFC] border border-blue-200 space-y-3 text-xs print:hidden"
        >
          <div class="flex items-center gap-2 font-extrabold text-[#002855]">
            <ShieldCheck class="w-4 h-4 text-[#0067AC]" />
            <span>{{ $l('Kadiv Final Approval & Remuneration Authorization Panel', 'Panel Approval Final Kadiv & Otorisasi Remuneration') }}</span>
          </div>

          <div v-if="['DRAFT', 'SUBMITTED'].includes(activeFormPayload.form.status)" class="grid grid-cols-1 md:grid-cols-3 gap-3">
            <div>
              <label class="block text-[10px] font-bold text-gray-600 mb-1">Remuneration Dept Head</label>
              <input v-model="remunForm.remuneration_dept_head_name" type="text" class="w-full bg-white rounded-xl px-3 py-1.5 border border-gray-200" />
            </div>
            <div>
              <label class="block text-[10px] font-bold text-gray-600 mb-1">Compensation Unit Head</label>
              <input v-model="remunForm.remuneration_unit_head_name" type="text" class="w-full bg-white rounded-xl px-3 py-1.5 border border-gray-200" />
            </div>
            <div>
              <label class="block text-[10px] font-bold text-gray-600 mb-1">Compensation Staff</label>
              <input v-model="remunForm.remuneration_staff_name" type="text" class="w-full bg-white rounded-xl px-3 py-1.5 border border-gray-200" />
            </div>
          </div>

          <div class="flex flex-wrap items-center gap-3">
            <input
              v-model="approvalNotes"
              type="text"
              :placeholder="$l('Optional Kadiv approval / revision notes...', 'Catatan Kadiv (opsional)...')"
              class="flex-1 min-w-[240px] bg-white rounded-xl px-3 py-2 border border-gray-200"
            />

            <template v-if="['DRAFT', 'SUBMITTED'].includes(activeFormPayload.form.status)">
              <button type="button" @click="handleFinalDecision('APPROVE')" :disabled="processing" class="px-5 py-2 rounded-full bg-emerald-600 hover:bg-emerald-700 text-white font-extrabold cursor-pointer flex items-center gap-1.5">
                <CheckCircle2 class="w-4 h-4" />
                <span>{{ $l('Final Approve (Kadiv)', 'Approval Final (Kadiv)') }}</span>
              </button>
              <button type="button" @click="handleFinalDecision('REVISED')" :disabled="processing" class="px-4 py-2 rounded-full bg-amber-500 hover:bg-amber-600 text-slate-950 font-bold cursor-pointer flex items-center gap-1.5">
                <RotateCcw class="w-3.5 h-3.5" />
                <span>{{ $l('Revise to Payment Details', 'Revisi ke Detail Pembayaran') }}</span>
              </button>
              <button type="button" @click="handleFinalDecision('REJECT')" :disabled="processing" class="px-4 py-2 rounded-full bg-rose-600 hover:bg-rose-700 text-white font-bold cursor-pointer flex items-center gap-1.5">
                <XCircle class="w-3.5 h-3.5" />
                <span>{{ $l('Reject', 'Tolak') }}</span>
              </button>
            </template>

            <button
              v-if="activeFormPayload.form.status === 'APPROVED_FINAL'"
              type="button"
              @click="handleFinalDecision('DISBURSE')"
              :disabled="processing"
              class="px-5 py-2 rounded-full bg-teal-600 hover:bg-teal-700 text-white font-extrabold cursor-pointer flex items-center gap-1.5"
            >
              <Banknote class="w-4 h-4" />
              <span>{{ $l('Mark Disbursed (Cair)', 'Tandai Cair (Disbursed)') }}</span>
            </button>
          </div>
        </div>
      </div>
    </template>

    <!-- PAYMENT FORMS LIST VIEW -->
    <template v-else>
      <SubpageHeader
        :back-label="$l('Back to Payment Submission', 'Kembali ke Pengajuan Pembayaran')"
        :title="$l('Payment Realization', 'Realisasi Pembayaran')"
        :badge="$l('Final Payment Realization', 'Realisasi Pembayaran Final')"
        :subtitle="$l('Consolidated payment realizations created from L&D-validated items, ready for Kadiv Final Approval, Remuneration verification, and Excel/PDF export.', 'Daftar Realisasi Pembayaran gabungan dari item tervalidasi di Detail Pembayaran untuk disetujui final oleh Kadiv & Remuneration.')"
        @back="emit('back')"
      />

      <div class="grid grid-cols-2 md:grid-cols-4 gap-3">
        <div class="bg-white rounded-2xl p-4 border border-gray-100 shadow-2xs">
          <span class="text-[10px] font-bold uppercase text-gray-400">{{ $l('Total Realizations', 'Total Realisasi') }}</span>
          <p class="text-xl font-extrabold text-gray-900 mt-0.5">{{ stats.total_count }}</p>
        </div>
        <div class="bg-white rounded-2xl p-4 border border-gray-100 shadow-2xs">
          <span class="text-[10px] font-bold uppercase text-gray-400">{{ $l('Pending Kadiv Approval', 'Menunggu Approval Kadiv') }}</span>
          <p class="text-xl font-extrabold text-amber-600 mt-0.5">{{ stats.submitted_count }}</p>
        </div>
        <div class="bg-white rounded-2xl p-4 border border-gray-100 shadow-2xs">
          <span class="text-[10px] font-bold uppercase text-gray-400">{{ $l('Final Approved / Disbursed', 'Disetujui Final / Cair') }}</span>
          <p class="text-xl font-extrabold text-emerald-700 mt-0.5">{{ stats.approved_final_count }}</p>
        </div>
        <div class="bg-white rounded-2xl p-4 border border-gray-100 shadow-2xs">
          <span class="text-[10px] font-bold uppercase text-gray-400">{{ $l('Total Approved Amount', 'Total Nominal Final') }}</span>
          <p class="text-lg font-extrabold font-mono text-[#0067AC] mt-0.5">{{ formatRupiah(stats.approved_amount) }}</p>
        </div>
      </div>

      <div class="bg-white rounded-3xl p-4 border border-gray-100 shadow-2xs flex flex-wrap items-center justify-between gap-3">
        <p class="text-xs text-gray-600 font-medium">
          {{ $l('Create new Payment Realizations by selecting L&D-validated items in Payment Details.', 'Buat Realisasi Pembayaran baru dengan memilih item yang sudah divalidasi di menu Detail Pembayaran.') }}
        </p>
        <div class="flex items-center gap-2">
          <button type="button" @click="fetchForms" class="px-3.5 py-2 rounded-xl bg-gray-100 hover:bg-gray-200 text-xs font-bold text-gray-700 cursor-pointer flex items-center gap-1.5">
            <RefreshCw class="w-3.5 h-3.5" :class="loading ? 'animate-spin' : ''" />
            <span>{{ $l('Refresh', 'Muat Ulang') }}</span>
          </button>
          <button type="button" @click="emit('open-payment-details')" class="px-4 py-2 rounded-xl bg-[#0067AC] hover:bg-[#00528c] text-white text-xs font-bold cursor-pointer flex items-center gap-1.5">
            <FileCheck2 class="w-3.5 h-3.5" />
            <span>{{ $l('Go to Payment Details', 'Buka Detail Pembayaran') }}</span>
          </button>
        </div>
      </div>

      <div class="bg-white rounded-3xl border border-gray-200 shadow-2xs overflow-hidden">
        <table class="w-full text-xs">
          <thead class="bg-[#F8FAFC] text-gray-700 font-extrabold border-b border-gray-200">
            <tr>
              <th class="px-4 py-3 text-left">Form Number</th>
              <th class="px-4 py-3 text-left">Form Date</th>
              <th class="px-4 py-3 text-left">Maker / Checker (L&amp;D)</th>
              <th class="px-4 py-3 text-left">Approver (Kadiv)</th>
              <th class="px-4 py-3 text-center">Items</th>
              <th class="px-4 py-3 text-right">Total Amount</th>
              <th class="px-4 py-3 text-center">Status</th>
              <th class="px-4 py-3 text-center">Actions</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-gray-100">
            <tr v-for="f in forms" :key="f.id" class="hover:bg-blue-50/30">
              <td class="px-4 py-3 font-mono font-extrabold text-[#002855]">{{ f.form_number }}</td>
              <td class="px-4 py-3 font-mono text-gray-600">{{ f.form_date ? String(f.form_date).slice(0, 10) : '-' }}</td>
              <td class="px-4 py-3">
                <div class="font-bold text-gray-900">{{ f.maker_name || '-' }}</div>
                <div class="text-[10px] text-gray-500">Checker: {{ f.checker_name || '-' }}</div>
              </td>
              <td class="px-4 py-3">
                <div class="font-bold text-gray-800">{{ f.approver_name || $l('Pending Kadiv', 'Menunggu Kadiv') }}</div>
              </td>
              <td class="px-4 py-3 text-center font-bold">{{ f.details_count ?? 0 }}</td>
              <td class="px-4 py-3 text-right font-mono font-extrabold text-[#0067AC]">{{ formatRupiah(f.total_amount) }}</td>
              <td class="px-4 py-3 text-center">
                <span class="px-2.5 py-1 rounded-full border text-[10px] font-bold" :class="pfStatusBadge(f.status)">{{ f.status }}</span>
              </td>
              <td class="px-4 py-3 text-center">
                <button
                  type="button"
                  @click="openFormDetail(f.id)"
                  class="px-3 py-1.5 rounded-xl bg-blue-50 hover:bg-blue-100 text-[#0067AC] font-bold text-[11px] inline-flex items-center gap-1 cursor-pointer"
                >
                  <Eye class="w-3.5 h-3.5" />
                  <span>{{ $l('Open Form', 'Buka Form') }}</span>
                </button>
              </td>
            </tr>
            <tr v-if="!loading && forms.length === 0">
              <td colspan="8" class="px-4 py-10 text-center text-gray-400">
                {{ $l('No Payment Realizations created yet. Validate items in Payment Details and click Create Payment Realization.', 'Belum ada Realisasi Pembayaran. Validasi item di Detail Pembayaran lalu klik Buat Realisasi Pembayaran.') }}
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </template>
  </div>
</template>
