<script setup>
import { ref, computed } from 'vue'
import {
  Wallet,
  Calendar,
  GraduationCap,
  FileCheck,
  CheckCircle2,
  ArrowUpRight,
  BarChart2,
  Receipt,
  Users,
  Award,
  Clock
} from 'lucide-vue-next'
import DataTable from '@/components/DataTable.vue'
import { useI18n } from '@/i18n'

const { l, t } = useI18n()
const chartScope = ref('H1')

const props = defineProps({
  kpis: {
    type: Object,
    required: true
  },
  trainingClasses: {
    type: Array,
    default: () => []
  },
  financials: {
    type: Array,
    default: () => []
  },
  tnaProposals: {
    type: Array,
    default: () => []
  }
})

const emit = defineEmits(['switch-view', 'open-modal', 'view-tna-detail'])

// Format Rupiah helper
function formatRupiah(num) {
  if (num === null || num === undefined) return 'Rp 0'
  return new Intl.NumberFormat('id-ID', {
    style: 'currency',
    currency: 'IDR',
    maximumFractionDigits: 0
  }).format(num)
}

// Prepare Priority Approval Queue dataset from pending classes, vouchers, and TNA
const priorityQueueData = computed(() => {
  const items = []

  // Pending Financial Vouchers
  props.financials.filter(f => f.status === 'PENDING_APPROVAL').forEach(f => {
    items.push({
      id: `TRX-${f.id}`,
      code: f.trx_number || `#TRX-2026-${String(f.id).padStart(3, '0')}`,
      type: l('Transaction (Reimbursement)', 'Transaksi (Penggantian Biaya)'),
      typeColor: 'text-[#0067AC]',
      title: f.description || l('Operational Training Expense Claim #{id}', 'Klaim Biaya Operasional Pelatihan #{id}', { id: f.id }),
      subtitle: `${formatRupiah(f.amount)} • ${l('Receipt Attached', 'Bukti Kuitansi Terlampir')}`,
      pic: f.maker?.name || l('Person in Charge', 'Penanggung Jawab'),
      picRole: l('Maker / PIC', 'Pembuat / PIC'),
      approvalPosition: l('Awaiting Manager / Checker', 'Menunggu Manajer / Pemeriksa'),
      approvalBadgeClass: 'bg-amber-50 text-amber-700',
      approvalDotClass: 'bg-amber-500',
      actionLabel: l('Review & Approve', 'Tinjau & Setujui'),
      actionType: 'voucher',
      entityId: f.id,
      date: f.created_at || '2026-05-10'
    })
  })

  // Pending Classes (Dual Control)
  props.trainingClasses.filter(c => c.dual_control_status === 'PENDING_CHECKER').forEach(c => {
    items.push({
      id: `CLS-${c.id}`,
      code: c.class_code || `#CLS-2026-${String(c.id).padStart(3, '0')}`,
      type: l('Class (Dual-Control)', 'Kelas (Kendali Ganda)'),
      typeColor: 'text-blue-600',
      title: `${c.program?.title || l('Training Batch', 'Angkatan Pelatihan')} - ${c.batch_name}`,
      subtitle: `${c.location_or_url || 'BWS Learning Center'} • ${(c.is_unlimited || !c.max_quota) ? l('Unlimited Quota', 'Kuota Tanpa Batas (Unlimited)') : l('Quota {quota} Participants', 'Kuota {quota} Peserta', { quota: c.max_quota })}`,
      pic: c.maker?.name || 'HC Training Maker',
      picRole: l('HC Maker', 'Pembuat HC'),
      approvalPosition: l('Awaiting HC Learning Head (Checker)', 'Menunggu Kepala Pembelajaran HC (Pemeriksa)'),
      approvalBadgeClass: 'bg-blue-50 text-blue-700',
      approvalDotClass: 'bg-blue-500',
      actionLabel: l('Checker Authorization', 'Otorisasi Pemeriksa'),
      actionType: 'class',
      entityId: c.id,
      date: c.created_at || '2026-05-12'
    })
  })

  // Pending TNA Proposals (Multi-Approval Pipeline)
  props.tnaProposals.filter(t => ['SUBMITTED', 'CHECKER_REVIEW', 'APPROVER_REVIEW', 'REVISION'].includes(t.status)).forEach(t => {
    let approvalPosition = l('Awaiting HCBP Review', 'Menunggu Tinjauan HCBP')
    let approvalBadgeClass = 'bg-purple-50 text-purple-700'
    let approvalDotClass = 'bg-purple-600'
    let actionLabel = l('HCBP Validation', 'Validasi HCBP')

    if (t.status === 'CHECKER_REVIEW') {
      approvalPosition = l('Awaiting HC Learning Checker', 'Menunggu Pemeriksa Pembelajaran HC')
      approvalBadgeClass = 'bg-blue-50 text-blue-700'
      approvalDotClass = 'bg-[#0067AC]'
      actionLabel = l('Checker Authorization', 'Otorisasi Pemeriksa')
    } else if (t.status === 'APPROVER_REVIEW') {
      approvalPosition = l('Awaiting HC Div Head / BoD', 'Menunggu Kepala Divisi HC / Direksi')
      approvalBadgeClass = 'bg-amber-50 text-amber-700'
      approvalDotClass = 'bg-amber-500'
      actionLabel = l('Div Head Sign-Off', 'Pengesahan Kadiv')
    } else if (t.status === 'REVISION') {
      approvalPosition = l('Requires Dept Head Revision', 'Perlu Revisi Kepala Departemen')
      approvalBadgeClass = 'bg-rose-50 text-rose-700'
      approvalDotClass = 'bg-rose-500'
      actionLabel = l('Revise Proposal', 'Perbaiki Usulan')
    }

    items.push({
      id: `TNA-${t.id}`,
      code: t.proposal_code || `#TNA-2026-${String(t.id).padStart(3, '0')}`,
      type: l('TNA (Annual Plan)', 'TNA (Perencanaan)'),
      typeColor: 'text-[#002855]',
      title: l('{dept} Division TNA Proposal - Year {year}', 'Usulan TNA Divisi {dept} - Tahun {year}', { dept: t.department, year: t.year }),
      subtitle: l('Estimated Budget: {budget} • {count} Training Items', 'Estimasi Anggaran: {budget} • {count} Mata Pelatihan', { budget: formatRupiah(t.total_budget_requested), count: t.items?.length || 0 }),
      pic: t.proposer?.name || 'Dept Head',
      picRole: l('Dept Head', 'Kepala Departemen'),
      approvalPosition,
      approvalBadgeClass,
      approvalDotClass,
      actionLabel,
      actionType: 'tna',
      entityId: t.id,
      date: t.created_at || '2026-05-15'
    })
  })

  return items
})

const mandatoryPct = computed(() => {
  const total = Number(props.kpis?.mandatory_total_count || 0)
  const passed = Number(props.kpis?.mandatory_passed_count || 0)
  if (!total) return 0
  return Math.round((passed / total) * 1000) / 10
})

const monthlyBars = computed(() => {
  const raw = Array.isArray(props.kpis?.monthly_realization) ? props.kpis.monthly_realization : []
  const baseMonths = ['JAN', 'FEB', 'MAR', 'APR', 'MAY', 'JUN', 'JUL', 'AUG', 'SEP', 'OCT', 'NOV', 'DEC']
  const fullSeries = baseMonths.map((name, idx) => {
    const found = raw.find(r => Number(r.month_num) === idx + 1)
    return {
      month: name,
      month_num: idx + 1,
      classes_count: Number(found?.classes_count || 0),
      disbursed_amount: Number(found?.disbursed_amount || 0)
    }
  })
  const sliced = chartScope.value === 'H1' ? fullSeries.slice(0, 6) : fullSeries
  const maxVal = Math.max(1, ...sliced.map(m => m.classes_count))
  return sliced.map(m => ({
    ...m,
    heightPct: m.classes_count > 0 ? Math.max(12, Math.round((m.classes_count / maxVal) * 95)) : 4,
    isPeak: m.classes_count > 0 && m.classes_count === maxVal
  }))
})

const upcomingAgenda = computed(() =>
  Array.isArray(props.kpis?.upcoming_agenda) ? props.kpis.upcoming_agenda : []
)

const priorityColumns = computed(() => [
  { key: 'code', label: l('Module & ID', 'Modul & ID'), sortable: true },
  { key: 'title', label: l('Activity Description', 'Deskripsi Aktivitas'), sortable: true },
  { key: 'pic', label: l('Requester / PIC', 'Pengaju / PIC'), sortable: true },
  { key: 'approvalPosition', label: l('Current Approval Stage', 'Posisi Persetujuan Saat Ini'), sortable: true },
  { key: 'date', label: l('Submission Date', 'Tanggal Pengajuan'), sortable: true, format: (val) => val ? val.substring(0, 10) : '-' }
])
</script>

<template>
  <div class="flex flex-col gap-5">
    
    <!-- Top 12-Col Dashboard Grid -->
    <div class="grid grid-cols-1 lg:grid-cols-12 gap-5">
      
      <!-- Left 8 Cols -->
      <div class="lg:col-span-8 flex flex-col gap-5">
        <div class="grid grid-cols-1 md:grid-cols-12 gap-5">
          
          <!-- BWS Training Budget Card -->
          <div class="md:col-span-5 flex flex-col gap-5">
            <div class="bg-white rounded-3xl p-5 shadow-sm flex-1 flex flex-col justify-between border border-gray-100">
              <div class="flex items-start justify-between mb-3">
                <div>
                  <h2 class="font-bold text-base text-gray-900">{{ $l('2026 L&D Budget Ceiling', 'Pagu Anggaran L&D 2026') }}</h2>
                  <p class="text-xs text-gray-400">{{ $l('Approved TNA Budget vs. Realization', 'Anggaran TNA Disetujui vs. Realisasi') }}</p>
                </div>
                <button
                  @click="emit('switch-view', 'tna')"
                  class="w-8 h-8 rounded-full bg-[#f4f6f5] flex items-center justify-center text-gray-600 hover:bg-[#0067AC] hover:text-white transition"
                  :title="$l('View TNA Details', 'Lihat Rincian TNA')"
                >
                  <ArrowUpRight class="w-4 h-4" />
                </button>
              </div>

              <!-- Green ATM Card Style -->
              <div class="bg-gradient-to-br from-[#002855] via-[#003876] to-[#0067AC] text-white rounded-2xl p-5 flex flex-col justify-between min-h-[165px] shadow-lg relative overflow-hidden">
                <div class="absolute -right-8 -bottom-8 w-36 h-36 rounded-full bg-white/5 pointer-events-none"></div>
                <div class="flex items-center justify-between relative z-10">
                  <div class="flex items-center gap-2">
                    <span class="font-bold text-sm tracking-wider uppercase">BANK WOORI SAUDARA</span>
                    <span class="w-1.5 h-1.5 rounded-full bg-[#00A0E9]"></span>
                  </div>
                  <span class="text-[10px] bg-white/15 px-2.5 py-0.5 rounded-full font-semibold text-sky-200">FY 2026</span>
                </div>
                <div class="my-3 relative z-10">
                  <p class="text-[11px] text-sky-200/90 mb-0.5">{{ $l('Total Approved Training Budget', 'Total Anggaran Pelatihan Disetujui') }}</p>
                  <p class="text-2xl font-bold tracking-tight text-white">
                    {{ formatRupiah(kpis.total_budget_approved || 0) }}
                  </p>
                </div>
                <div class="flex items-center justify-between text-xs text-sky-200/90 pt-2 border-t border-white/15 relative z-10">
                  <span>{{ $l('Utilized:', 'Terserap:') }} <strong class="text-white">{{ formatRupiah(kpis.total_budget_disbursed || 0) }} ({{ kpis.budget_utilization_pct || 0 }}%)</strong></span>
                  <span class="text-white font-medium">{{ kpis.total_programs_count ?? 0 }} {{ $l('Programs', 'Program') }}</span>
                </div>
              </div>
            </div>

            <!-- Mandatory Certification KPI Card -->
            <div class="bg-white rounded-3xl px-5 py-4 shadow-sm flex items-center justify-between border border-gray-100">
              <div>
                <p class="text-xs text-gray-400 mb-0.5">{{ $l('Mandatory Certification Fulfillment (YTD)', 'Realisasi Sertifikasi Wajib (Tahun Berjalan)') }}</p>
                <p class="text-xl font-bold text-gray-900">
                  {{ kpis.mandatory_passed_count ?? 0 }} / {{ kpis.mandatory_total_count ?? 0 }} {{ $l('Passed', 'Lulus') }}
                </p>
              </div>
              <span class="bg-[#0067AC] text-white text-xs font-semibold px-3 py-1 rounded-full">
                {{ mandatoryPct }}% {{ $l('Achieved', 'Tercapai') }}
              </span>
            </div>
          </div>

          <!-- Monthly Training Implementation Bar Chart -->
          <div class="md:col-span-7 bg-white rounded-3xl p-5 shadow-sm flex flex-col justify-between border border-gray-100">
            <div class="flex flex-wrap items-center justify-between gap-2">
              <div class="flex items-center gap-2.5">
                <div class="w-9 h-9 rounded-full bg-[#f4f6f5] flex items-center justify-center text-gray-600">
                  <BarChart2 class="w-4 h-4 text-[#0067AC]" />
                </div>
                <div>
                  <h2 class="font-bold text-base text-gray-900">{{ $l('Class Realization & Budget Absorption', 'Realisasi Kelas & Serapan Anggaran') }}</h2>
                  <p class="text-[11px] text-gray-400">{{ $l('Monthly Training Operations Monitoring', 'Pemantauan Bulanan Operasional Pelatihan') }}</p>
                </div>
              </div>
              <div class="bg-[#f4f6f5] p-1 rounded-full flex items-center text-xs font-medium">
                <button
                  type="button"
                  @click="chartScope = 'H1'"
                  class="px-3 py-1 rounded-full transition cursor-pointer"
                  :class="chartScope === 'H1' ? 'bg-[#0067AC] text-white font-semibold shadow-xs' : 'text-gray-500 hover:text-gray-800'"
                >
                  {{ $l('H1', 'Semester 1') }}
                </button>
                <button
                  type="button"
                  @click="chartScope = 'FULL'"
                  class="px-3 py-1 rounded-full transition cursor-pointer"
                  :class="chartScope === 'FULL' ? 'bg-[#0067AC] text-white font-semibold shadow-xs' : 'text-gray-500 hover:text-gray-800'"
                >
                  {{ $l('Full Year', 'Satu Tahun Penuh') }}
                </button>
              </div>
            </div>

            <!-- Real Data Chart Bars -->
            <div class="mt-6 flex gap-4 items-end h-52 relative">
              <div
                class="flex-1 h-full grid gap-2 sm:gap-3 items-end pt-8"
                :class="chartScope === 'H1' ? 'grid-cols-6' : 'grid-cols-12'"
              >
                <div
                  v-for="bar in monthlyBars"
                  :key="bar.month"
                  class="flex flex-col items-center gap-2 h-full justify-end relative group cursor-pointer"
                >
                  <div class="absolute -top-7 bg-gray-900 text-white text-[10px] font-semibold px-2 py-0.5 rounded-md shadow-md opacity-0 group-hover:opacity-100 transition whitespace-nowrap pointer-events-none z-10">
                    {{ bar.classes_count }} {{ $l('Classes', 'Kelas') }}
                    <div class="absolute left-1/2 -bottom-1 -translate-x-1/2 w-1.5 h-1.5 bg-gray-900 rotate-45"></div>
                  </div>
                  <div
                    class="w-full max-w-[42px] rounded-full transition hover:brightness-95"
                    :class="bar.classes_count === 0 ? 'bg-gray-200' : bar.isPeak ? 'bg-[#0067AC] shadow-sm' : 'bg-[#93C5FD]'"
                    :style="{ height: `${bar.heightPct}%` }"
                  ></div>
                  <span class="text-[10px] sm:text-[11px]" :class="bar.isPeak ? 'font-bold text-[#0067AC]' : 'text-gray-400 group-hover:text-gray-700'">{{ bar.month }}</span>
                </div>
              </div>
            </div>

          </div>
        </div>

        <!-- Priority Review & Approval Queue DataTable -->
        <DataTable
          :data="priorityQueueData"
          :columns="priorityColumns"
          date-key="date"
          :title="$l('Priority Review & Approval Queue', 'Antrean Tinjauan & Persetujuan Prioritas')"
          :subtitle="$l('Cross-module items (Programs, Classes, Tasks, Transactions, Reports) awaiting action', 'Dokumen lintas modul (Program, Kelas, Tugas, Transaksi, Laporan) yang membutuhkan tindakan')"
          export-filename="bws_priority_approval_queue"
          :default-per-page="5"
        >
          <!-- Custom Header Action: Switch to Transaction Module -->
          <template #actions>
            <button
              @click="emit('switch-view', 'transaction')"
              class="text-xs font-semibold text-[#0067AC] hover:text-[#003876] hover:underline flex items-center gap-1.5 transition"
            >
              {{ $l('View All Transactions & Approvals', 'Lihat Semua Transaksi & Persetujuan') }} &rarr;
            </button>
          </template>

          <!-- Custom Cell: Modul & ID -->
          <template #cell-code="{ row }">
            <span class="font-mono text-xs font-bold block" :class="row.typeColor">{{ row.code }}</span>
            <span class="text-[11px] text-gray-400">{{ row.type }}</span>
          </template>

          <!-- Custom Cell: Deskripsi Aktivitas -->
          <template #cell-title="{ row }">
            <div class="max-w-[260px]">
              <p class="font-semibold text-gray-900 leading-tight truncate">{{ row.title }}</p>
              <p class="text-[11px] text-gray-400 mt-0.5 truncate">{{ row.subtitle }}</p>
            </div>
          </template>

          <!-- Custom Cell: Pengaju / PIC -->
          <template #cell-pic="{ row }">
            <div class="max-w-[180px]">
              <p class="font-medium text-gray-800 truncate">{{ row.pic }}</p>
              <p class="text-[11px] text-gray-400 truncate">{{ row.picRole }}</p>
            </div>
          </template>

          <!-- Custom Cell: Posisi Approval -->
          <template #cell-approvalPosition="{ row }">
            <span
              class="inline-flex items-center gap-1.5 text-xs font-medium px-3 py-1 rounded-full whitespace-nowrap"
              :class="row.approvalBadgeClass"
            >
              <span class="w-1.5 h-1.5 rounded-full shrink-0" :class="row.approvalDotClass"></span>
              {{ row.approvalPosition }}
            </span>
          </template>

          <!-- Custom Action Column Slot -->
          <template #action="{ row }">
            <button
              v-if="row.actionType === 'voucher'"
              @click="emit('open-modal', 'modal-transaction')"
              class="inline-flex items-center justify-center bg-[#0067AC] text-white text-xs font-semibold px-4 py-1.5 rounded-full hover:bg-[#00528c] transition whitespace-nowrap shadow-xs"
            >
              {{ row.actionLabel }}
            </button>
            <button
              v-else-if="row.actionType === 'class'"
              @click="emit('open-modal', 'modal-class')"
              class="inline-flex items-center justify-center bg-blue-600 text-white text-xs font-semibold px-4 py-1.5 rounded-full hover:bg-blue-700 transition whitespace-nowrap shadow-xs"
            >
              {{ row.actionLabel }}
            </button>
            <button
              v-else-if="row.actionType === 'tna'"
              @click="emit('view-tna-detail', row.entityId); emit('switch-view', 'tna')"
              class="inline-flex items-center justify-center bg-[#002855] text-white text-xs font-semibold px-4 py-1.5 rounded-full hover:bg-[#003876] transition whitespace-nowrap shadow-xs"
            >
              {{ row.actionLabel }}
            </button>
            <button
              v-else
              @click="emit('switch-view', row.actionType)"
              class="inline-flex items-center justify-center bg-gray-100 hover:bg-gray-200 text-gray-800 text-xs font-semibold px-4 py-1.5 rounded-full transition whitespace-nowrap"
            >
              {{ row.actionLabel }}
            </button>
          </template>
        </DataTable>

      </div>

      <!-- Right 4 Cols -->
      <div class="lg:col-span-4 flex flex-col gap-5">
        
        <!-- Total Jam Pelatihan (LIS) Card -->
        <div class="bg-white rounded-3xl p-5 shadow-sm flex flex-col justify-between border border-gray-100">
          <div class="flex items-start justify-between">
            <div>
              <h2 class="font-bold text-base text-gray-900">{{ $l('Total Training Hours (LIS)', 'Total Jam Pelatihan (LIS)') }}</h2>
              <p class="text-xs text-gray-400">{{ $l('Cumulative BWS Employee Learning Hours', 'Akumulasi Jam Belajar Karyawan BWS') }}</p>
            </div>
            <button
              @click="emit('switch-view', 'participants')"
              class="w-8 h-8 rounded-full bg-[#f4f6f5] flex items-center justify-center text-gray-600 hover:bg-[#0067AC] hover:text-white transition"
              :title="$l('View Participants', 'Lihat Peserta')"
            >
              <ArrowUpRight class="w-4 h-4" />
            </button>
          </div>
          
          <div class="text-center my-4">
            <p class="text-3xl font-bold text-gray-900 font-mono">
              {{ Number(kpis.total_training_hours || 0).toLocaleString('id-ID') }}
              <span class="text-sm text-gray-400 font-normal font-sans">{{ $l('Hours', 'Jam') }}</span>
            </p>
            <p class="text-[11px] text-[#0067AC] font-semibold mt-0.5">
              {{ kpis.total_participants ?? 0 }} {{ $l('Total Enrollments', 'Total Peserta Terdaftar') }}
            </p>
          </div>

          <!-- Real Monthly Sparkline -->
          <div class="h-16 flex items-end justify-between gap-1 pt-3 border-t border-gray-100">
            <div
              v-for="bar in monthlyBars.slice(0, 6)"
              :key="`sp-${bar.month}`"
              class="flex-1 rounded-t transition-all"
              :class="bar.classes_count > 0 ? 'bg-[#0067AC]' : 'bg-gray-100'"
              :style="{ height: `${bar.heightPct}%` }"
              :title="`${bar.month}: ${bar.classes_count} ${$l('Classes', 'Kelas')}`"
            ></div>
          </div>
        </div>

        <!-- Upcoming / Active Class Agenda -->
        <div class="bg-white rounded-3xl p-5 shadow-sm flex flex-col gap-4 border border-gray-100">
          <div class="flex items-center justify-between">
            <div>
              <h2 class="font-bold text-base text-gray-900">{{ $l('Class Schedule Agenda', 'Agenda Jadwal Kelas') }}</h2>
              <p class="text-xs text-gray-400">{{ $l('Active & Scheduled Classes at BWS', 'Kelas Aktif & Terjadwal di BWS') }}</p>
            </div>
            <span class="text-xs font-semibold bg-[#EBF4FC] text-[#0067AC] px-2.5 py-1 rounded-full">
              {{ upcomingAgenda.length }} {{ $l(upcomingAgenda.length === 1 ? 'Batch' : 'Batches', 'Angkatan') }}
            </span>
          </div>

          <div v-if="upcomingAgenda.length === 0" class="py-6 text-center text-xs text-gray-400 font-medium border border-dashed border-gray-200 rounded-2xl">
            {{ $l('No scheduled classes recorded yet.', 'Belum ada jadwal kelas yang tercatat.') }}
          </div>

          <div v-else class="space-y-3">
            <div
              v-for="ag in upcomingAgenda"
              :key="ag.id"
              class="p-3 rounded-2xl bg-[#f8faf9] border border-gray-100 flex items-start justify-between gap-2"
            >
              <div class="min-w-0">
                <span class="text-[10px] font-bold text-[#0067AC] uppercase tracking-wide block truncate">{{ ag.category }}</span>
                <p class="font-semibold text-xs text-gray-900 mt-0.5 truncate">{{ ag.title }}</p>
                <p class="text-[11px] text-gray-400 truncate">
                  {{ ag.start_date || '-' }}<span v-if="ag.end_date"> - {{ ag.end_date }}</span> • {{ ag.location }}
                </p>
              </div>
              <span
                class="px-2 py-0.5 rounded-full text-[10px] font-bold shrink-0"
                :class="ag.status === 'APPROVED' ? 'bg-emerald-50 text-emerald-700' : 'bg-amber-50 text-amber-700'"
              >
                {{ ag.status === 'APPROVED' ? $l('Approved', 'Disetujui') : $l('Pending', 'Menunggu') }}
              </span>
            </div>
          </div>
        </div>

      </div>

    </div>

  </div>
</template>

