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
  ArrowLeft
} from 'lucide-vue-next'
import apiClient from '@/api/client'
import { useI18n } from '@/i18n'
import AuditTrailPanel from '@/components/AuditTrailPanel.vue'

const { l, formatLocaleDate } = useI18n()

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
  return !submitting.value
})

function setPercentAmount(pct) {
  if (!sourceItem.value || sourceItem.value._remaining <= 0) return
  transferAmount.value = Math.floor((sourceItem.value._remaining * pct) / 100)
}

async function submitTransfer() {
  if (!canSubmit.value) return
  submitting.value = true
  feedback.value = { type: '', text: '' }

  try {
    const { data } = await apiClient.post('/tna/budget-transfers', {
      tna_proposal_id: selectedProposal.value.id,
      source_tna_item_id: sourceItem.value.id,
      destination_tna_item_id: destItem.value.id,
      transfer_amount: numericAmount.value,
      reason: reason.value.trim() || null
    })

    feedback.value = {
      type: 'success',
      text: data.message || l('TNA budget transfer completed successfully.', 'Transfer anggaran TNA berhasil diproses.')
    }

    transferAmount.value = 0
    reason.value = ''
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
  { key: 'reason', label: l('Reason / Notes', 'Alasan / Catatan') }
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
      <div v-if="!loading && eligibleProposals.length === 0" class="p-8 rounded-2xl bg-amber-50/70 border border-amber-200 text-center space-y-2">
        <AlertTriangle class="w-8 h-8 text-amber-600 mx-auto" />
        <p class="text-sm font-bold text-amber-900">
          {{ l('No Approved & Open TNA available for budget transfer.', 'Belum ada dokumen TNA berstatus Approved & Aktif (Open) untuk transfer anggaran.') }}
        </p>
        <p class="text-xs text-amber-700">
          {{ l('Only TNA proposals with APPROVED workflow status and Active cycle status can perform budget reallocations.', 'Pemindahan anggaran hanya dapat dilakukan pada dokumen TNA yang telah disetujui (APPROVED) dan status siklusnya masih Aktif / Open.') }}
        </p>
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
                <span class="font-bold text-gray-700">{{ l('Remaining Budget', 'Remaining Budget (Sisa)') }}</span>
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
                <span class="font-bold text-gray-700">{{ l('Remaining Budget', 'Remaining Budget (Sisa)') }}</span>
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
          <div class="text-xs space-y-0.5">
            <span class="font-bold text-gray-900 block">{{ row.source_program_name }}</span>
            <span class="text-[10px] font-mono text-rose-700 block">
              {{ formatRupiah(row.source_budget_before) }} <ArrowRight class="w-2.5 h-2.5 inline" /> {{ formatRupiah(row.source_budget_after) }}
            </span>
          </div>
        </template>

        <template #cell-destination_program_name="{ row }">
          <div class="text-xs space-y-0.5">
            <span class="font-bold text-gray-900 block">{{ row.destination_program_name }}</span>
            <span class="text-[10px] font-mono text-emerald-700 block">
              {{ formatRupiah(row.dest_budget_before) }} <ArrowRight class="w-2.5 h-2.5 inline" /> {{ formatRupiah(row.dest_budget_after) }}
            </span>
          </div>
        </template>

        <template #cell-transfer_amount="{ row }">
          <span class="font-mono font-extrabold text-[#0067AC]">{{ formatRupiah(row.transfer_amount) }}</span>
        </template>

        <template #cell-reason="{ row }">
          <span class="text-xs text-gray-600">{{ row.reason || '-' }}</span>
        </template>
      </DataTable>
    </div>

    <AuditTrailPanel entity-types="TnaProposal" />
  </div>
</template>
