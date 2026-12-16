<script setup>
import { ref, computed, watch } from 'vue'
import {
  X,
  Receipt,
  Scale,
  Paperclip,
  FileUp,
  CheckCircle2,
  AlertCircle,
  Wallet,
  Users,
  Layers
} from 'lucide-vue-next'
import apiClient from '@/api/client'
import AppSearchableSelect from '@/components/AppSearchableSelect.vue'
import AppNumberInput from '@/components/AppNumberInput.vue'
import { useI18n } from '@/i18n'

const { l, locale } = useI18n()

const props = defineProps({
  show: Boolean,
  classes: {
    type: Array,
    default: () => []
  }
})

const emit = defineEmits(['close', 'submitted'])

const loadingPrograms = ref(false)
const loadingClaimable = ref(false)
const submitting = ref(false)
const errorMessage = ref('')

const programs = ref([])
const claimable = ref(null) // { program, bulky_claims, employee_classes, totals }

// Claim Form State
const claimScope = ref('BULKY') // 'BULKY' | 'EMPLOYEE'
const selectedProgramId = ref(null)
const selectedClassId = ref(null)
const selectedEnrollmentId = ref(null)
const description = ref('')
const receiptFile = ref(null)
const receiptInputRef = ref(null)

// Editable claim amounts keyed by budget_key
const claimAmounts = ref({})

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

function liveRemaining(row) {
  const base = Number(row.base_budget || 0)
  const claimed = Number(row.total_claimed || 0)
  const currentInput = Number(claimAmounts.value[row.key] || 0)
  return base - claimed - currentInput
}

function labelForItem(item) {
  return locale.value === 'en' ? (item.label_en || item.key) : (item.label_id || item.key)
}

async function loadPrograms() {
  loadingPrograms.value = true
  errorMessage.value = ''
  try {
    const { data } = await apiClient.get('/transactions/claimable')
    programs.value = data.programs || []
    if (!selectedProgramId.value && programs.value.length > 0) {
      const firstWithBudget = programs.value.find(p => Number(p.total_budget || 0) > 0) || programs.value[0]
      selectedProgramId.value = firstWithBudget.id
    } else if (selectedProgramId.value) {
      await loadProgramClaimable(selectedProgramId.value)
    }
  } catch (err) {
    errorMessage.value = err.response?.data?.message || l('Failed to load programs for budget claim.', 'Gagal memuat daftar program untuk klaim anggaran.')
  } finally {
    loadingPrograms.value = false
  }
}

async function loadProgramClaimable(programId) {
  if (!programId) {
    claimable.value = null
    return
  }
  loadingClaimable.value = true
  errorMessage.value = ''
  claimAmounts.value = {}
  selectedClassId.value = null
  selectedEnrollmentId.value = null

  try {
    const { data } = await apiClient.get('/transactions/claimable', {
      params: { program_id: programId }
    })
    claimable.value = data.claimable || null

    if (claimable.value?.employee_classes?.length > 0) {
      selectedClassId.value = claimable.value.employee_classes[0].id
      const firstWithItems = claimable.value.employee_classes[0].enrollments?.find(e => e.items?.length > 0)
        || claimable.value.employee_classes[0].enrollments?.[0]
      selectedEnrollmentId.value = firstWithItems?.class_enrollment_id || null
    }
  } catch (err) {
    errorMessage.value = err.response?.data?.message || l('Failed to load claimable budget balances.', 'Gagal memuat sisa anggaran yang dapat diklaim.')
  } finally {
    loadingClaimable.value = false
  }
}

watch(
  () => props.show,
  (isOpen) => {
    if (isOpen) {
      errorMessage.value = ''
      description.value = ''
      receiptFile.value = null
      claimAmounts.value = {}
      loadPrograms()
    }
  }
)

watch(selectedProgramId, (newId) => {
  if (props.show && newId) {
    loadProgramClaimable(newId)
  }
})

watch(claimScope, () => {
  claimAmounts.value = {}
  errorMessage.value = ''
})

watch(selectedClassId, (newClsId) => {
  claimAmounts.value = {}
  if (!claimable.value) return
  const cls = (claimable.value.employee_classes || []).find(c => Number(c.id) === Number(newClsId))
  const firstEnroll = cls?.enrollments?.find(e => e.items?.length > 0) || cls?.enrollments?.[0]
  selectedEnrollmentId.value = firstEnroll?.class_enrollment_id || null
})

watch(selectedEnrollmentId, () => {
  claimAmounts.value = {}
})

const programOptions = computed(() =>
  programs.value.map(p => ({
    value: p.id,
    label: `${p.program_code} — ${p.title}`,
    subLabel: `${l('Total Budget:', 'Total RAB:')} ${formatRupiah(p.total_budget)} • ${p.classes_count || 0} Class`
  }))
)

const classOptions = computed(() =>
  (claimable.value?.employee_classes || []).map(c => ({
    value: c.id,
    label: `${c.class_code} — ${c.batch_name}`,
    subLabel: `${c.enrollments?.length || 0} ${l('Enrolled', 'Peserta')}`
  }))
)

const selectedClassObj = computed(() =>
  (claimable.value?.employee_classes || []).find(c => Number(c.id) === Number(selectedClassId.value)) || null
)

const enrollmentOptions = computed(() =>
  (selectedClassObj.value?.enrollments || []).map(e => ({
    value: e.class_enrollment_id,
    label: `${e.participant_name} (${e.nik || '-'})`,
    subLabel: `${e.position || '-'} • ${l('Remaining:', 'Sisa:')} ${formatRupiah(e.total_remaining)}`
  }))
)

const selectedEnrollmentObj = computed(() =>
  (selectedClassObj.value?.enrollments || []).find(e => Number(e.class_enrollment_id) === Number(selectedEnrollmentId.value)) || null
)

// Rows shown in the claim table depending on claimScope
const activeBudgetLines = computed(() => {
  if (!claimable.value) return []
  if (claimScope.value === 'BULKY') {
    return (claimable.value.bulky_claims || []).filter(
      item => Number(item.base_budget) > 0 || Number(item.total_claimed) > 0
    )
  }
  return selectedEnrollmentObj.value?.items || []
})

const totalClaimAmount = computed(() =>
  activeBudgetLines.value.reduce((acc, row) => acc + Number(claimAmounts.value[row.key] || 0), 0)
)

const hasExceededLine = computed(() =>
  activeBudgetLines.value.some(row => Number(claimAmounts.value[row.key] || 0) > 0 && liveRemaining(row) < 0)
)

function fillFullRemaining(row) {
  claimAmounts.value[row.key] = Number(row.remaining_claimable || 0)
}

function onReceiptFileChange(e) {
  const f = e.target?.files?.[0]
  if (f) {
    receiptFile.value = f
    errorMessage.value = ''
  }
}

async function submit() {
  errorMessage.value = ''

  if (!selectedProgramId.value) {
    errorMessage.value = l('Please select a Training Program first.', 'Silakan pilih Program Pelatihan terlebih dahulu.')
    return
  }
  if (claimScope.value === 'EMPLOYEE' && (!selectedClassId.value || !selectedEnrollmentId.value)) {
    errorMessage.value = l('Please select Class Batch and Employee first.', 'Silakan pilih Batch Kelas dan Karyawan terlebih dahulu.')
    return
  }

  const lines = activeBudgetLines.value
    .map(row => ({
      budget_key: row.key,
      amount: Number(claimAmounts.value[row.key] || 0)
    }))
    .filter(l => l.amount > 0)

  if (lines.length === 0) {
    errorMessage.value = l('Please enter a payment/claim amount (> Rp 0) for at least one budget component.', 'Masukkan nominal pembayaran/klaim (> Rp 0) minimal pada 1 komponen budget.')
    return
  }

  if (!description.value?.trim()) {
    errorMessage.value = l('Transaction details / purpose are required.', 'Rincian transaksi / keperluan klaim wajib diisi.')
    return
  }

  if (!receiptFile.value) {
    errorMessage.value = l('Receipt / invoice proof file (PDF/JPG/PNG) must be uploaded.', 'Berkas bukti kwitansi / nota (PDF/JPG/PNG) wajib diunggah.')
    return
  }

  submitting.value = true
  try {
    const formData = new FormData()
    formData.append('claim_scope', claimScope.value)
    formData.append('training_program_id', String(selectedProgramId.value))
    if (selectedClassId.value) formData.append('training_class_id', String(selectedClassId.value))
    if (claimScope.value === 'EMPLOYEE' && selectedEnrollmentId.value) {
      formData.append('class_enrollment_id', String(selectedEnrollmentId.value))
    }
    formData.append('description', description.value.trim())
    formData.append('claim_lines', JSON.stringify(lines))
    formData.append('receipt_file', receiptFile.value)

    const { data } = await apiClient.post('/transactions', formData, {
      headers: { 'Content-Type': 'multipart/form-data' }
    })

    emit('submitted', data.message || l('Payment / claim transaction has been submitted to Checker.', 'Pembayaran / klaim berhasil dikirim ke Verifikator.'))
    emit('close')
  } catch (err) {
    errorMessage.value = err.response?.data?.message || l('Failed to submit payment / claim.', 'Gagal mengajukan pembayaran / klaim.')
  } finally {
    submitting.value = false
  }
}
</script>

<template>
  <div v-if="show" class="fixed inset-0 z-50 overflow-y-auto flex items-center justify-center p-4">
    <div class="fixed inset-0 bg-slate-950/70 backdrop-blur-xs transition-opacity" @click="emit('close')"></div>

    <div class="relative bg-white rounded-3xl max-w-4xl w-full max-h-[92vh] flex flex-col shadow-2xl border border-gray-100 z-10 animate-scaleIn overflow-hidden">
      <!-- Modal Header -->
      <div class="px-6 py-4 border-b border-gray-100 flex items-center justify-between bg-[#F8FAFC]">
        <div class="flex items-center gap-3">
          <div class="w-9 h-9 rounded-full bg-emerald-50 text-[#0067AC] flex items-center justify-center font-bold">
            <Receipt class="w-4 h-4" />
          </div>
          <div>
            <h3 class="font-bold text-base text-gray-900">{{ $l('Payment (Company / Vendor) & Claim / Reimburse', 'Pembayaran (Perusahaan / Vendor) & Klaim / Reimburse') }}</h3>
            <p class="text-xs text-gray-500">{{ $l('Pay company/vendor costs (Bulky) or employee reimbursements against program budgets with receipt proof', 'Input pembayaran vendor (Bulky) atau klaim/reimburse karyawan terhadap pagu anggaran beserta bukti kwitansi') }}</p>
          </div>
        </div>
        <button @click="emit('close')" class="w-8 h-8 rounded-full bg-gray-100 hover:bg-gray-200 text-gray-500 flex items-center justify-center transition cursor-pointer">
          <X class="w-4 h-4" />
        </button>
      </div>

      <!-- Scrollable Modal Body -->
      <form @submit.prevent="submit" class="p-6 overflow-y-auto space-y-5 text-xs">
        <div v-if="errorMessage" class="p-3.5 rounded-2xl bg-rose-50 border border-rose-200 text-rose-800 flex items-center gap-2 font-semibold">
          <AlertCircle class="w-4 h-4 shrink-0 text-rose-600" />
          <span>{{ errorMessage }}</span>
        </div>

        <!-- Step 1: Program & Claim Scope Selector -->
        <div class="grid grid-cols-1 lg:grid-cols-12 gap-4 items-end">
          <div class="lg:col-span-7">
            <label class="block font-bold text-gray-700 mb-1.5">{{ $l('Select Training Program', 'Pilih Program Pelatihan') }} *</label>
            <AppSearchableSelect
              v-model="selectedProgramId"
              :options="programOptions"
              :placeholder="$l('-- Select Training Program --', '-- Pilih Program Pelatihan --')"
              :search-placeholder="$l('Search program code or title...', 'Cari kode atau judul program...')"
              input-class="bg-[#f4f6f5] rounded-xl px-3.5 py-2.5 border-transparent font-semibold text-gray-900"
            />
          </div>

          <div class="lg:col-span-5">
            <label class="block font-bold text-gray-700 mb-1.5">{{ $l('Transaction Type / Scope', 'Jenis Transaksi / Sumber Budget') }} *</label>
            <div class="grid grid-cols-2 gap-1.5 p-1 bg-gray-100 rounded-xl">
              <button
                type="button"
                @click="claimScope = 'BULKY'"
                class="px-3 py-2 rounded-lg font-bold transition flex items-center justify-center gap-1.5 cursor-pointer text-[11px]"
                :class="claimScope === 'BULKY' ? 'bg-[#0067AC] text-white shadow-2xs' : 'text-gray-600 hover:text-gray-900'"
              >
                <Layers class="w-3.5 h-3.5 shrink-0" />
                <span>{{ $l('Payment (Bulky / Vendor)', 'Pembayaran (Bulky / Vendor)') }}</span>
              </button>
              <button
                type="button"
                @click="claimScope = 'EMPLOYEE'"
                class="px-3 py-2 rounded-lg font-bold transition flex items-center justify-center gap-1.5 cursor-pointer text-[11px]"
                :class="claimScope === 'EMPLOYEE' ? 'bg-[#0067AC] text-white shadow-2xs' : 'text-gray-600 hover:text-gray-900'"
              >
                <Users class="w-3.5 h-3.5 shrink-0" />
                <span>{{ $l('Claim (Per Employee)', 'Klaim (Per Karyawan)') }}</span>
              </button>
            </div>
          </div>
        </div>

        <!-- Program Budget Ceiling & Remaining / Over-Budget Strip -->
        <div v-if="claimable" class="grid grid-cols-1 sm:grid-cols-3 gap-3">
          <div class="p-3 rounded-2xl bg-[#F8FAFC] border border-gray-200">
            <p class="text-[10px] font-bold uppercase text-gray-500">{{ $l('Company / Vendor (BULKY)', 'Perusahaan / Vendor (BULKY)') }}</p>
            <p
              class="text-sm font-extrabold font-mono mt-0.5"
              :class="Number(claimable.totals?.bulky_remaining || 0) < 0 ? 'text-rose-600' : 'text-gray-900'"
            >
              {{ formatVarianceRupiah(claimable.totals?.bulky_remaining) }}
            </p>
            <p class="text-[10px] text-gray-500">
              {{ $l('Ceiling:', 'Pagu:') }} {{ formatRupiah(claimable.totals?.bulky_budget) }} &bull;
              {{ $l('Realized:', 'Klaim:') }} {{ formatRupiah(claimable.totals?.bulky_claimed) }}
            </p>
          </div>
          <div class="p-3 rounded-2xl bg-[#F8FAFC] border border-gray-200">
            <p class="text-[10px] font-bold uppercase text-gray-500">{{ $l('Employee / Reimburse (EMPLOYEE)', 'Karyawan / Reimburse') }}</p>
            <p
              class="text-sm font-extrabold font-mono mt-0.5"
              :class="Number(claimable.totals?.employee_remaining || 0) < 0 ? 'text-rose-600' : 'text-[#0067AC]'"
            >
              {{ formatVarianceRupiah(claimable.totals?.employee_remaining) }}
            </p>
            <p class="text-[10px] text-gray-500">
              {{ $l('Ceiling:', 'Pagu:') }} {{ formatRupiah(claimable.totals?.employee_budget) }} &bull;
              {{ $l('Realized:', 'Klaim:') }} {{ formatRupiah(claimable.totals?.employee_claimed) }}
            </p>
          </div>
          <div class="p-3 rounded-2xl bg-[#EBF4FC] border border-blue-200">
            <p class="text-[10px] font-bold uppercase text-[#002855]">{{ $l('Total Program Balance / Variance', 'Total Sisa / Selisih Pagu RAB') }}</p>
            <p
              class="text-sm font-extrabold font-mono mt-0.5"
              :class="Number(claimable.totals?.grand_remaining || 0) < 0 ? 'text-rose-600' : 'text-[#002855]'"
            >
              {{ formatVarianceRupiah(claimable.totals?.grand_remaining) }}
            </p>
            <p class="text-[10px] text-[#0067AC]">
              {{ $l('Total Cap:', 'Total Pagu:') }} {{ formatRupiah(claimable.totals?.grand_budget) }} &bull;
              {{ $l('Realized:', 'Terpakai:') }} {{ formatRupiah(claimable.totals?.grand_claimed) }}
            </p>
          </div>
        </div>

        <!-- EMPLOYEE SCOPE PICKERS: Class Batch -> Enrolled Employee -->
        <div v-if="claimScope === 'EMPLOYEE' && claimable" class="grid grid-cols-1 md:grid-cols-2 gap-4 p-4 rounded-2xl bg-blue-50/50 border border-blue-100">
          <div>
            <label class="block font-bold text-[#002855] mb-1.5">{{ $l('Class Batch', 'Pilih Batch Kelas') }} *</label>
            <AppSearchableSelect
              v-model="selectedClassId"
              :options="classOptions"
              :placeholder="$l('-- Select Class Batch --', '-- Pilih Batch Kelas --')"
              :search-placeholder="$l('Search class batch...', 'Cari batch kelas...')"
              input-class="bg-white rounded-xl px-3 py-2 border-blue-200 font-semibold text-gray-900"
            />
          </div>

          <div>
            <label class="block font-bold text-[#002855] mb-1.5">{{ $l('Employee / Student in Class', 'Pilih Karyawan Peserta Kelas') }} *</label>
            <AppSearchableSelect
              v-model="selectedEnrollmentId"
              :options="enrollmentOptions"
              :placeholder="$l('-- Select Employee --', '-- Pilih Karyawan --')"
              :search-placeholder="$l('Search name or NIK...', 'Cari nama atau NIK...')"
              input-class="bg-white rounded-xl px-3 py-2 border-blue-200 font-semibold text-gray-900"
            />
          </div>
        </div>

        <!-- Claimable Budget Table -->
        <div class="border border-gray-200 rounded-2xl overflow-hidden">
          <div class="px-4 py-3 bg-[#F8FAFC] border-b border-gray-200 flex items-center justify-between">
            <span class="font-bold text-gray-800 flex items-center gap-1.5">
              <Wallet class="w-4 h-4 text-[#0067AC]" />
              <span>
                {{ claimScope === 'BULKY'
                  ? $l('Bulky Program Budget Components', 'Rincian Budget Bulky (Tab Depan Program)')
                  : $l(`Employee Allocated Budget: ${selectedEnrollmentObj?.participant_name || '-'}`, `Alokasi Budget Karyawan: ${selectedEnrollmentObj?.participant_name || '-'}`) }}
              </span>
            </span>
            <span class="font-mono font-extrabold text-[#002855]">
              {{ $l('Current Claim Total:', 'Total Klaim Ini:') }} {{ formatRupiah(totalClaimAmount) }}
            </span>
          </div>

          <div v-if="loadingClaimable || loadingPrograms" class="p-6 text-center text-gray-400">
            {{ $l('Loading claimable budget lines...', 'Memuat saldo budget yang dapat diklaim...') }}
          </div>

          <div v-else-if="activeBudgetLines.length === 0" class="p-6 text-center text-gray-400">
            {{ claimScope === 'BULKY'
              ? $l('This program has no Bulky budget configured on Tab 1 yet.', 'Program ini belum memiliki nominal budget Bulky pada Tab Depan.')
              : $l('Selected employee has no allocated per-employee budget in Tab 3 yet.', 'Karyawan ini belum memiliki alokasi budget pada Tab Budget per Karyawan.') }}
          </div>

          <div v-else class="overflow-x-auto max-h-60 overflow-y-auto">
            <table class="w-full text-left border-collapse text-xs">
              <thead class="bg-gray-50 text-[10px] font-bold text-gray-600 uppercase border-b border-gray-200 sticky top-0 z-10">
                <tr>
                  <th class="py-2.5 px-3">{{ $l('Budget Component', 'Komponen Biaya') }}</th>
                  <th class="py-2.5 px-3 text-right">{{ $l('Budget Ceiling (Pagu)', 'Pagu Budget') }}</th>
                  <th class="py-2.5 px-3 text-right">{{ $l('Claimed', 'Sudah Diklaim') }}</th>
                  <th class="py-2.5 px-3 text-right">{{ $l('Remaining / Over-Budget', 'Sisa / Selisih Pagu') }}</th>
                  <th class="py-2.5 px-3 w-56 text-right">{{ $l('Payment / Claim Amount', 'Nominal Pembayaran / Klaim') }}</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-gray-100">
                <tr v-for="row in activeBudgetLines" :key="row.key" class="hover:bg-blue-50/15">
                  <td class="py-2.5 px-3">
                    <div class="flex items-center gap-1.5">
                      <span class="w-1.5 h-1.5 rounded-full shrink-0" :class="row.is_custom ? 'bg-emerald-500' : 'bg-[#0067AC]'"></span>
                      <span class="font-bold text-gray-900">{{ labelForItem(row) }}</span>
                    </div>
                  </td>
                  <td class="py-2.5 px-3 text-right font-mono font-semibold text-gray-800">{{ formatRupiah(row.base_budget) }}</td>
                  <td class="py-2.5 px-3 text-right font-mono">
                    <span class="text-gray-700">{{ formatRupiah(row.total_claimed) }}</span>
                    <span v-if="row.claimed_pending > 0" class="block text-[9px] text-amber-600 font-semibold">
                      ({{ $l('Pending:', 'Antrean:') }} {{ formatRupiah(row.claimed_pending) }})
                    </span>
                  </td>
                  <td class="py-2.5 px-3 text-right font-mono font-bold">
                    <span :class="liveRemaining(row) < 0 ? 'text-rose-600 font-extrabold' : (liveRemaining(row) > 0 ? 'text-emerald-700' : 'text-gray-500')">
                      {{ formatVarianceRupiah(liveRemaining(row)) }}
                    </span>
                    <span
                      v-if="liveRemaining(row) < 0"
                      class="block text-[9px] font-bold text-rose-600 uppercase"
                    >
                      Over Budget
                    </span>
                  </td>
                  <td class="py-2.5 px-3">
                    <div class="flex items-center gap-1.5">
                      <div class="flex-1">
                        <AppNumberInput
                          v-model="claimAmounts[row.key]"
                          prefix="Rp"
                          size="sm"
                          align="right"
                          placeholder="0"
                        />
                      </div>
                      <button
                        v-if="row.remaining_claimable > 0"
                        type="button"
                        @click="fillFullRemaining(row)"
                        class="px-2 py-1.5 rounded-lg bg-[#EBF4FC] hover:bg-[#d5e9f8] text-[#0067AC] text-[10px] font-bold shrink-0 cursor-pointer"
                        :title="$l('Fill remaining budget ceiling', 'Isi sesuai sisa pagu')"
                      >
                        Full
                      </button>
                    </div>
                    <p
                      v-if="Number(claimAmounts[row.key] || 0) > 0 && liveRemaining(row) < 0"
                      class="text-[10px] text-rose-600 font-bold text-right mt-0.5 font-mono"
                    >
                      {{ $l('Over-budget variance:', 'Selisih Over Budget:') }} {{ formatVarianceRupiah(liveRemaining(row)) }}
                    </p>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>

        <!-- Description & Receipt File Proof Upload -->
        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
          <div>
            <label class="block font-bold text-gray-700 mb-1.5">{{ $l('Transaction Details / Purpose', 'Rincian Transaksi / Keperluan') }} *</label>
            <textarea
              v-model="description"
              rows="2"
              :placeholder="$l('e.g. Hotel & airfare reimbursement for Batch 1...', 'mis. Klaim akomodasi hotel & transportasi Batch 1...')"
              class="w-full bg-[#f4f6f5] rounded-xl px-3.5 py-2.5 border border-gray-200 focus:bg-white focus:border-[#0067AC] focus:outline-none"
              required
            ></textarea>
          </div>

          <div>
            <label class="block font-bold text-gray-700 mb-1.5">{{ $l('Upload Receipt / Invoice Proof (PDF/JPG/PNG)', 'Unggah Bukti Kwitansi / Nota (PDF/JPG/PNG)') }} *</label>
            <input
              ref="receiptInputRef"
              type="file"
              accept=".pdf,.jpg,.jpeg,.png"
              @change="onReceiptFileChange"
              class="hidden"
            />
            <div class="p-3 rounded-xl bg-[#f4f6f5] border border-dashed border-gray-300 flex items-center justify-between gap-2">
              <div class="flex items-center gap-2 min-w-0">
                <Paperclip class="w-4 h-4 text-[#0067AC] shrink-0" />
                <span class="truncate font-semibold" :class="receiptFile ? 'text-gray-900' : 'text-gray-400'">
                  {{ receiptFile ? receiptFile.name : $l('No receipt file uploaded yet', 'Belum ada berkas bukti diunggah') }}
                </span>
              </div>
              <button
                type="button"
                @click="receiptInputRef?.click()"
                class="px-3 py-1.5 rounded-xl bg-white hover:bg-gray-50 border border-gray-300 font-bold text-gray-700 flex items-center gap-1 shrink-0 cursor-pointer"
              >
                <FileUp class="w-3.5 h-3.5 text-[#0067AC]" />
                <span>{{ $l('Upload', 'Pilih Berkas') }}</span>
              </button>
            </div>
          </div>
        </div>

        <div
          class="p-3 rounded-2xl border flex items-start gap-2.5"
          :class="hasExceededLine ? 'bg-rose-50 border-rose-200 text-rose-900' : 'bg-emerald-50 border-emerald-200 text-emerald-900'"
        >
          <Scale class="w-4 h-4 shrink-0 mt-0.5" :class="hasExceededLine ? 'text-rose-600' : 'text-[#0067AC]'" />
          <p class="text-[11px] leading-tight">
            <template v-if="hasExceededLine">
              <strong>{{ $l('Over-Budget Notice:', 'Peringatan Melebihi Pagu:') }}</strong>
              {{ $l('Entered payment/claim exceeds the planned budget ceiling. Submission is still allowed and the over-budget variance is marked in red parentheses.', 'Nominal melebihi pagu anggaran. Pengajuan tetap diperbolehkan dan selisih over-budget ditandai merah dalam tanda kurung.') }}
            </template>
            <template v-else-if="$locale === 'en'">
              <strong>Budget Ceiling & Four-Eyes Control:</strong> Payments (Company/Vendor) and Claims (Per-Employee) are tracked against planned budgets (including pending Checker queue), and Makers cannot approve their own submissions.
            </template>
            <template v-else>
              <strong>Kendali Pagu & Kontrol Ganda:</strong> Pembayaran Vendor (Bulky) maupun Klaim Karyawan dimonitor terhadap pagu RAB (termasuk antrean pending Verifikator), dan pengaju tidak dapat menyetujui pengajuannya sendiri.
            </template>
          </p>
        </div>

        <div class="flex items-center justify-end gap-3 pt-3 border-t border-gray-100">
          <button type="button" @click="emit('close')" class="px-4 py-2 rounded-full bg-gray-100 hover:bg-gray-200 text-gray-700 font-semibold transition cursor-pointer">
            {{ $t('common.cancel') }}
          </button>
          <button
            type="submit"
            :disabled="submitting || totalClaimAmount <= 0"
            class="px-5 py-2.5 rounded-full bg-[#0067AC] hover:bg-[#00528c] text-white font-bold transition shadow-sm disabled:opacity-50 cursor-pointer"
          >
            {{ submitting ? $l('Submitting...', 'Mengirim...') : $l('Submit Payment / Claim', 'Ajukan Pembayaran / Klaim') }}
          </button>
        </div>
      </form>
    </div>
  </div>
</template>

<style scoped>
@keyframes scaleIn {
  from { opacity: 0; transform: scale(0.96); }
  to { opacity: 1; transform: scale(1); }
}
.animate-scaleIn {
  animation: scaleIn 0.2s cubic-bezier(0.16, 1, 0.3, 1) forwards;
}
</style>
