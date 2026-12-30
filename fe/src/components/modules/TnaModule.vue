<script setup>
import { ref, computed, onMounted } from 'vue'
import {
  ClipboardList,
  Plus,
  Wallet,
  CheckCircle,
  Clock,
  Building2,
  FileText,
  ExternalLink,
  ChevronRight,
  ShieldCheck,
  AlertTriangle,
  RotateCcw,
  Calendar,
  Layers,
  Eye,
  Edit3,
  Trash2,
  Download,
  CheckCircle2,
  TrendingUp,
  Info,
  X
} from 'lucide-vue-next'
import { computed as vueComputed } from 'vue'
import { useI18n } from '@/i18n'
import { useConfirm } from '@/composables/useConfirm'
import apiClient from '@/api/client'
import AuditTrailPanel from '@/components/AuditTrailPanel.vue'

const { l, t } = useI18n()
const { confirmAction } = useConfirm()

const props = defineProps({
  tnaProposals: {
    type: Array,
    default: () => []
  },
  canManageTna: {
    type: Boolean,
    default: true
  }
})

const emit = defineEmits(['create-tna', 'view-tna-detail', 'edit-tna', 'refresh-list'])

const loading = ref(false)
const localProposals = ref([])
const deletingId = ref(null)
const deleteModalOpen = ref(false)
const targetDeleteProposal = ref(null)
const flashMessage = ref({ type: '', text: '' })
const updatingStatusId = ref(null)

async function toggleTnaStatus(row) {
  const newStatus = row.tna_status === 'Aktif' ? 'Closed' : 'Aktif'
  const ok = await confirmAction({
    title: newStatus === 'Closed' ? l('Close TNA Period?', 'Tutup Periode TNA?') : l('Reopen TNA Period?', 'Buka Kembali Periode TNA?'),
    message: l(`Are you sure you want to change TNA ${row.year} status to "${newStatus}"?`, `Apakah Anda yakin ingin mengubah status TNA ${row.year} menjadi "${newStatus}"?`),
    confirmText: l('Yes, Submit', 'Ya, Kirim'),
    variant: newStatus === 'Closed' ? 'danger' : 'primary'
  })
  if (!ok) return

  updatingStatusId.value = row.id
  try {
    const { data } = await apiClient.post(`/tna/${row.id}/status`, {
      tna_status: newStatus
    })
    row.tna_status = newStatus
    flashMessage.value = {
      type: 'success',
      text: l(
        `TNA ${row.year} status has been changed to ${newStatus === 'Aktif' ? 'Active' : 'Closed'}.`,
        `Status TNA Tahun ${row.year} berhasil diubah menjadi ${newStatus === 'Aktif' ? 'Aktif' : 'Ditutup'}.`
      )
    }
    setTimeout(() => {
      flashMessage.value = { type: '', text: '' }
    }, 4000)
  } catch (err) {
    flashMessage.value = {
      type: 'error',
      text: err.response?.data?.message || l('Failed to update TNA status.', 'Gagal mengubah status TNA.')
    }
  } finally {
    updatingStatusId.value = null
  }
}

function formatRupiah(num) {
  if (num === null || num === undefined) return 'Rp 0'
  return new Intl.NumberFormat('id-ID', {
    style: 'currency',
    currency: 'IDR',
    maximumFractionDigits: 0
  }).format(num)
}

async function loadTnaList() {
  loading.value = true
  try {
    const { data } = await apiClient.get('/tna')
    localProposals.value = data.proposals || []
  } catch (err) {
    console.error('Failed to load TNA list:', err)
    localProposals.value = props.tnaProposals
  } finally {
    loading.value = false
  }
}

onMounted(() => {
  loadTnaList()
})

const annualTnaList = computed(() => {
  const list = localProposals.value.length > 0 ? localProposals.value : props.tnaProposals
  // Urutkan tahun dari yang terbaru
  return [...list].sort((a, b) => Number(b.year) - Number(a.year))
})

const tnaColumns = vueComputed(() => [
  { key: 'year', label: l('Year', 'Tahun'), sortable: true, align: 'center', width: '100px' },
  {
    key: 'total_budget_requested',
    label: l('Investment (Projection)', 'Proyeksi Investasi'),
    sortable: true,
    align: 'right',
    format: val => formatRupiah(val)
  },
  {
    key: 'realization_amount',
    label: l('Realization', 'Realisasi'),
    sortable: true,
    align: 'right',
    format: val => formatRupiah(val)
  },
  { key: 'realization_percentage', label: l('Realization (%)', 'Persentase (%)'), sortable: true, align: 'center', width: '160px' },
  {
    key: 'minimum_regulator_investment',
    label: l('Regulator Target (Min)', 'Target Minimum Regulator'),
    sortable: true,
    align: 'right',
    format: val => (val ? formatRupiah(val) : '-')
  },
  { key: 'tna_status', label: l('TNA Status', 'Status TNA'), sortable: true, align: 'center', width: '130px' },
  { key: 'status', label: l('Approval Status', 'Status Persetujuan'), sortable: true, align: 'center', width: '160px' }
])

// KPI Metrics
const totalInvestment = computed(() => {
  return annualTnaList.value.reduce((sum, item) => sum + Number(item.total_budget_requested || 0), 0)
})

const totalRealization = computed(() => {
  return annualTnaList.value.reduce((sum, item) => sum + Number(item.realization_amount || 0), 0)
})

const totalRemaining = computed(() => {
  return Math.max(0, totalInvestment.value - totalRealization.value)
})

const overallPercentage = computed(() => {
  if (totalInvestment.value <= 0) return 0
  return Math.round((totalRealization.value / totalInvestment.value) * 100)
})

function confirmDelete(proposal) {
  targetDeleteProposal.value = proposal
  deleteModalOpen.value = true
}

async function executeDelete() {
  if (!targetDeleteProposal.value) return
  deletingId.value = targetDeleteProposal.value.id
  try {
    const { data } = await apiClient.delete(`/tna/${targetDeleteProposal.value.id}`)
    flashMessage.value = {
      type: 'success',
      text: l(
        `TNA Document for Year ${targetDeleteProposal.value.year} has been deleted.`,
        `Dokumen TNA Tahun ${targetDeleteProposal.value.year} berhasil dihapus.`
      )
    }
    deleteModalOpen.value = false
    targetDeleteProposal.value = null
    await loadTnaList()
    emit('refresh-list')
    setTimeout(() => {
      flashMessage.value = { type: '', text: '' }
    }, 5000)
  } catch (err) {
    flashMessage.value = {
      type: 'error',
      text: err.response?.data?.message || l('Failed to delete TNA document.', 'Gagal menghapus dokumen TNA.')
    }
  } finally {
    deletingId.value = null
  }
}
</script>

<template>
  <div class="flex flex-col gap-6">

    <!-- Top Alert Notification -->
    <div
      v-if="flashMessage.text"
      class="p-4 rounded-xl text-xs font-semibold flex items-center justify-between shadow-xs transition animate-fadeIn"
      :class="flashMessage.type === 'error' ? 'bg-rose-50 text-rose-800 border border-rose-200' : 'bg-emerald-50 text-emerald-800 border border-emerald-200'"
    >
      <div class="flex items-center gap-2">
        <CheckCircle2 v-if="flashMessage.type !== 'error'" class="w-4 h-4 text-emerald-600" />
        <AlertTriangle v-else class="w-4 h-4 text-rose-600" />
        <span>{{ flashMessage.text }}</span>
      </div>
      <button @click="flashMessage = { type: '', text: '' }" class="hover:opacity-75">
        <X class="w-4 h-4" />
      </button>
    </div>

    <!-- Summary KPI Cards -->
    <div class="grid grid-cols-2 md:grid-cols-4 gap-4">
      <div class="bg-white rounded-2xl p-4 shadow-2xs border border-gray-100 flex items-center gap-3">
        <div class="w-10 h-10 rounded-xl bg-blue-50 text-[#0067AC] flex items-center justify-center font-bold">
          <Calendar class="w-5 h-5" />
        </div>
        <div>
          <p class="text-[11px] text-gray-400 font-medium">{{ $l('Recorded Years', 'Tahun Terdata') }}</p>
          <p class="text-lg font-extrabold text-gray-900">{{ annualTnaList.length }} {{ $l(annualTnaList.length === 1 ? 'Fiscal Year' : 'Fiscal Years', 'Tahun Anggaran') }}</p>
        </div>
      </div>

      <div class="bg-white rounded-2xl p-4 shadow-2xs border border-gray-100 flex items-center gap-3">
        <div class="w-10 h-10 rounded-xl bg-indigo-50 text-indigo-700 flex items-center justify-center font-bold">
          <Wallet class="w-5 h-5" />
        </div>
        <div>
          <p class="text-[11px] text-gray-400 font-medium">{{ $l('Total Investment Projection', 'Total Proyeksi Investasi') }}</p>
          <p class="text-lg font-extrabold text-gray-900 font-mono">{{ formatRupiah(totalInvestment) }}</p>
        </div>
      </div>

      <div class="bg-white rounded-2xl p-4 shadow-2xs border border-gray-100 flex items-center gap-3">
        <div class="w-10 h-10 rounded-xl bg-emerald-50 text-emerald-700 flex items-center justify-center font-bold">
          <CheckCircle class="w-5 h-5" />
        </div>
        <div>
          <p class="text-[11px] text-gray-400 font-medium">{{ $l('Total Cumulative Realization', 'Total Realisasi Kumulatif') }}</p>
          <p class="text-lg font-extrabold text-emerald-700 font-mono">{{ formatRupiah(totalRealization) }}</p>
        </div>
      </div>

      <div class="bg-white rounded-2xl p-4 shadow-2xs border border-gray-100 flex items-center gap-3">
        <div class="w-10 h-10 rounded-xl bg-amber-50 text-amber-700 flex items-center justify-center font-bold">
          <TrendingUp class="w-5 h-5" />
        </div>
        <div>
          <p class="text-[11px] text-gray-400 font-medium">{{ $l('Average Realization Rate', 'Rata-rata Capaian Realisasi') }}</p>
          <div class="flex items-center gap-2">
            <p class="text-lg font-extrabold text-gray-900 font-mono">{{ overallPercentage }}%</p>
            <span class="text-[10px] text-gray-400">{{ $l('Remaining', 'Sisa') }} {{ formatRupiah(totalRemaining) }}</span>
          </div>
        </div>
      </div>
    </div>

    <!-- Standard BWS LIS DataTable for TNA Annual Plan -->
    <DataTable
      :data="annualTnaList"
      :columns="tnaColumns"
      export-filename="rencana_tna_tahunan_bws"
      :show-date-range="false"
      :default-per-page="10"
      :footer-note="$l('Note: Each fiscal year has only 1 bank-wide Master TNA proposal under banking regulations and BWS standards.', 'Catatan: Setiap tahun anggaran hanya memiliki 1 usulan TNA Induk bank-wide sesuai ketentuan perbankan dan standar BWS.')"
    >
      <!-- Custom Cell: Tahun -->
      <template #cell-year="{ row }">
        <span
          class="inline-flex items-center justify-center px-3 py-1 rounded-full text-xs font-extrabold"
          :class="row.year === 2026 ? 'bg-[#0067AC] text-white shadow-2xs' : 'bg-gray-100 text-gray-700'"
        >
          {{ row.year }}
        </span>
      </template>

      <!-- Custom Cell: Investment -->
      <template #cell-total_budget_requested="{ row }">
        <span class="font-mono font-bold text-gray-900">{{ formatRupiah(row.total_budget_requested) }}</span>
      </template>

      <!-- Custom Cell: Realization -->
      <template #cell-realization_amount="{ row }">
        <span class="font-mono font-bold text-emerald-700">{{ formatRupiah(row.realization_amount) }}</span>
      </template>

      <!-- Custom Cell: % Percentage -->
      <template #cell-realization_percentage="{ row }">
        <div class="flex items-center justify-center gap-2">
          <div class="w-16 bg-gray-100 rounded-full h-2 overflow-hidden hidden sm:block">
            <div
              class="h-2 rounded-full transition-all duration-500"
              :class="[
                Number(row.realization_percentage) >= 90 ? 'bg-emerald-500' :
                Number(row.realization_percentage) >= 50 ? 'bg-[#0067AC]' : 'bg-amber-500'
              ]"
              :style="{ width: `${Math.min(100, row.realization_percentage || 0)}%` }"
            ></div>
          </div>
          <span
            class="font-mono font-extrabold text-xs px-2 py-0.5 rounded-full"
            :class="[
              Number(row.realization_percentage) >= 90 ? 'bg-emerald-50 text-emerald-700' :
              Number(row.realization_percentage) >= 50 ? 'bg-blue-50 text-[#0067AC]' : 'bg-amber-50 text-amber-700'
            ]"
          >
            {{ row.realization_percentage || (row.total_budget_requested ? Math.round((Number(row.realization_amount)/Number(row.total_budget_requested))*100) : 0) }}%
          </span>
        </div>
      </template>

      <!-- Custom Cell: Regulator Target -->
      <template #cell-minimum_regulator_investment="{ row }">
        <span class="font-mono text-gray-500">
          {{ row.minimum_regulator_investment ? formatRupiah(row.minimum_regulator_investment) : '-' }}
        </span>
      </template>

      <!-- Custom Cell: Status TNA (Aktif / Closed) -->
      <template #cell-tna_status="{ row }">
        <button
          v-if="canManageTna"
          @click="toggleTnaStatus(row)"
          :disabled="updatingStatusId === row.id"
          class="inline-flex items-center gap-1.5 text-xs font-extrabold px-3 py-1 rounded-full cursor-pointer transition hover:opacity-85 shadow-2xs"
          :class="row.tna_status === 'Aktif' ? 'bg-emerald-50 text-emerald-700 border border-emerald-300' : 'bg-gray-100 text-gray-600 border border-gray-300'"
          :title="$l(`Click to change status to ${row.tna_status === 'Aktif' ? 'Closed' : 'Active'}`, `Klik untuk mengubah status menjadi ${row.tna_status === 'Aktif' ? 'Ditutup' : 'Aktif'}`)"
        >
          <span
            class="w-2 h-2 rounded-full shrink-0"
            :class="row.tna_status === 'Aktif' ? 'bg-emerald-500 animate-pulse' : 'bg-gray-400'"
          ></span>
          <span>{{ row.tna_status === 'Closed' ? $l('Closed', 'Ditutup') : $l('Active', 'Aktif') }}</span>
        </button>
        <span
          v-else
          class="inline-flex items-center gap-1.5 text-xs font-extrabold px-3 py-1 rounded-full"
          :class="row.tna_status === 'Aktif' ? 'bg-emerald-50 text-emerald-700 border border-emerald-300' : 'bg-gray-100 text-gray-600 border border-gray-300'"
        >
          <span
            class="w-2 h-2 rounded-full shrink-0"
            :class="row.tna_status === 'Aktif' ? 'bg-emerald-500' : 'bg-gray-400'"
          ></span>
          <span>{{ row.tna_status === 'Closed' ? $l('Closed', 'Ditutup') : $l('Active', 'Aktif') }}</span>
        </span>
      </template>

      <!-- Custom Cell: Status Dokumen -->
      <template #cell-status="{ row }">
        <div class="flex flex-col items-center gap-1">
          <span
            class="inline-flex items-center gap-1.5 text-[10px] font-bold px-2.5 py-0.5 rounded-full whitespace-nowrap"
            :class="[
              row.status === 'APPROVED' ? 'bg-emerald-50 text-emerald-700 border border-emerald-200' :
              row.status === 'REJECTED' ? 'bg-rose-50 text-rose-700 border border-rose-200' :
              row.status === 'REVISED' ? 'bg-amber-50 text-amber-700 border border-amber-200' :
              'bg-blue-50 text-[#0067AC] border border-blue-200'
            ]"
          >
            <span
              class="w-1.5 h-1.5 rounded-full shrink-0"
              :class="row.status === 'APPROVED' ? 'bg-emerald-500' : row.status === 'REJECTED' ? 'bg-rose-500' : row.status === 'REVISED' ? 'bg-amber-500' : 'bg-[#0067AC] animate-pulse'"
            ></span>
            {{ row.status === 'APPROVED' ? $l('Final Approved', 'Disetujui Final') : row.status === 'REJECTED' ? $l('Rejected', 'Ditolak') : row.status === 'REVISED' ? $l('Needs Revision', 'Perlu Revisi') : row.status === 'DRAFT' ? 'Draft' : $l('Pending Review', 'Menunggu Persetujuan') }}
          </span>
          <span v-if="row.approval_status_badge && row.status !== 'APPROVED'" class="text-[10px] text-gray-500 font-medium text-center leading-tight max-w-[190px]">
            {{ row.approval_status_badge }}
          </span>
        </div>
      </template>

      <!-- Action Column -->
      <template #action="{ row }">
        <div class="inline-flex items-center gap-1 justify-center bg-gray-50 p-1 rounded-xl border border-gray-200">
          <button
            @click="emit('view-tna-detail', row.id)"
            class="px-2.5 py-1 rounded-lg text-xs font-bold text-[#0067AC] hover:bg-[#0067AC] hover:text-white transition flex items-center gap-1 cursor-pointer"
            :title="$l('View TNA (Program Breakdown & Remaining Budget)', 'Lihat TNA (Rincian Program & Sisa Anggaran)')"
          >
            <Eye class="w-3.5 h-3.5" />
            <span>{{ $t('common.detail') }}</span>
          </button>
          <span class="text-gray-300">|</span>
          <button
            v-if="canManageTna"
            @click="emit('edit-tna', row.id)"
            class="px-2.5 py-1 rounded-lg text-xs font-bold text-amber-700 hover:bg-amber-600 hover:text-white transition flex items-center gap-1 cursor-pointer"
            :title="$l('Edit TNA (Update Budget Ceiling & Programs)', 'Ubah TNA (Sesuaikan Pagu & Program)')"
          >
            <Edit3 class="w-3.5 h-3.5" />
            <span>{{ $t('common.edit') }}</span>
          </button>
          <span v-if="canManageTna" class="text-gray-300">|</span>
          <button
            v-if="canManageTna"
            @click="confirmDelete(row)"
            class="px-2.5 py-1 rounded-lg text-xs font-bold text-rose-600 hover:bg-rose-600 hover:text-white transition flex items-center gap-1 cursor-pointer"
            :title="$l('Delete TNA (Remove Annual Plan)', 'Hapus TNA (Hapus Rencana Tahunan)')"
          >
            <Trash2 class="w-3.5 h-3.5" />
            <span>{{ $t('common.delete') }}</span>
          </button>
        </div>
      </template>
    </DataTable>

    <!-- Delete Confirmation Modal -->
    <div
      v-if="deleteModalOpen"
      class="fixed inset-0 z-50 bg-black/50 backdrop-blur-xs flex items-center justify-center p-4"
    >
      <div class="bg-white rounded-3xl max-w-md w-full p-6 shadow-2xl border border-gray-100 flex flex-col gap-4 animate-scaleUp">
        <div class="flex items-center gap-3">
          <div class="w-12 h-12 rounded-2xl bg-rose-50 text-rose-600 flex items-center justify-center font-bold shrink-0">
            <Trash2 class="w-6 h-6" />
          </div>
          <div>
            <h3 class="text-base font-extrabold text-gray-900">{{ $l('Delete TNA Document', 'Hapus Dokumen TNA') }}</h3>
            <p class="text-xs text-gray-500">{{ $l('Annual Plan Deletion Confirmation', 'Konfirmasi Penghapusan Rencana Tahunan') }}</p>
          </div>
        </div>

        <div class="bg-rose-50/70 p-3.5 rounded-2xl border border-rose-100 text-xs text-rose-800 leading-relaxed">
          <template v-if="$locale === 'en'">
            Are you sure you want to delete TNA document <strong>Year {{ targetDeleteProposal?.year }}</strong> ({{ targetDeleteProposal?.proposal_code }})?
            <br><br>
            <span class="font-bold">Warning:</span> All training work program items and budget ceilings for this year will be removed from the system.
          </template>
          <template v-else>
            Apakah Anda yakin ingin menghapus dokumen TNA <strong>Tahun {{ targetDeleteProposal?.year }}</strong> ({{ targetDeleteProposal?.proposal_code }})?
            <br><br>
            <span class="font-bold">Peringatan:</span> Seluruh rincian program kerja pelatihan dan pagu anggaran untuk tahun ini akan dihapus dari sistem.
          </template>
        </div>

        <div class="flex items-center justify-end gap-2.5 pt-2">
          <button
            @click="deleteModalOpen = false; targetDeleteProposal = null"
            class="px-4 py-2 rounded-xl text-xs font-bold text-gray-600 hover:bg-gray-100 transition cursor-pointer"
          >
            {{ $t('common.cancel') }}
          </button>
          <button
            @click="executeDelete"
            :disabled="!!deletingId"
            class="px-4 py-2 rounded-xl text-xs font-bold bg-rose-600 hover:bg-rose-700 text-white shadow-sm transition flex items-center gap-1.5 cursor-pointer disabled:opacity-50"
          >
            <Trash2 class="w-3.5 h-3.5" />
            <span>{{ deletingId ? $l('Deleting...', 'Menghapus...') : $l('Yes, Delete Now', 'Ya, Hapus Sekarang') }}</span>
          </button>
        </div>
      </div>
    </div>

    <AuditTrailPanel entity-types="TnaProposal" />

  </div>
</template>
