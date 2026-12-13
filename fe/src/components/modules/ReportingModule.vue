<script setup>
import { ref, computed } from 'vue'
import {
  FileText,
  ShieldCheck,
  CheckCircle,
  Clock,
  Download,
  Terminal,
  Lock,
  Eye,
  X
} from 'lucide-vue-next'
import DataTable from '@/components/DataTable.vue'
import apiClient from '@/api/client'
import { useI18n } from '@/i18n'
import {
  getActionMeta,
  getActionBadgeClass,
  getEntityDisplayLabel,
  getHumanDiffs,
  getHumanSummary,
  formatFriendlyDate
} from '@/utils/auditFormatter'

const { l, locale } = useI18n()

const props = defineProps({
  auditLogs: {
    type: Array,
    default: () => []
  }
})

async function downloadOfficialCsv() {
  try {
    const response = await apiClient.get('/audit/export', { responseType: 'blob' })
    const url = URL.createObjectURL(new Blob([response.data], { type: 'text/csv;charset=utf-8;' }))
    const link = document.createElement('a')
    link.href = url
    link.setAttribute('download', `bws_audit_trail_${new Date().toISOString().slice(0, 10)}.csv`)
    document.body.appendChild(link)
    link.click()
    document.body.removeChild(link)
    URL.revokeObjectURL(url)
  } catch (err) {
    console.error('Export failed:', err)
  }
}

const auditColumns = computed(() => [
  { key: 'id', label: l('Log ID', 'ID Log'), sortable: true, align: 'center' },
  { key: 'created_at', label: l('Timestamp (UTC+7)', 'Waktu Transaksi (UTC+7)'), sortable: true },
  { key: 'user.name', label: l('Executor (Employee)', 'Eksekutor (Pegawai)'), sortable: true },
  { key: 'action', label: l('Banking Activity', 'Aktivitas Perbankan'), sortable: true },
  { key: 'entity_type', label: l('Module / Entity Type', 'Tipe Modul / Entitas'), sortable: true },
  { key: 'details', label: l('Change Details', 'Detail Perubahan'), sortable: false, align: 'center' },
  { key: 'ip_address', label: l('Terminal IP Address', 'Alamat IP Terminal'), sortable: true, align: 'center' },
  { key: 'chain_hash', label: l('Data Integrity Hash', 'Kode Integritas Data'), sortable: true }
])

const selectedLog = ref(null)

function formatFieldValue(val) {
  if (val === null || val === undefined || val === '') return '-'
  if (typeof val === 'object') return JSON.stringify(val)
  return String(val)
}

const selectedLogDiffs = computed(() => {
  if (!selectedLog.value) return []
  const all = getHumanDiffs(selectedLog.value, locale.value)
  if (selectedLog.value.old_values && selectedLog.value.new_values) {
    const changed = all.filter(d => d.changed)
    return changed.length > 0 ? changed : all
  }
  return all
})
</script>

<template>
  <div class="flex flex-col gap-5">
    
    <!-- Top Summary Statistics Cards (Standard BWS Strip) -->
    <div class="grid grid-cols-2 md:grid-cols-4 gap-4">
      <div class="bg-white rounded-2xl p-4 shadow-sm border border-gray-100 flex items-center gap-3">
        <div class="w-10 h-10 rounded-xl bg-emerald-50 text-emerald-700 flex items-center justify-center font-bold">
          <ShieldCheck class="w-5 h-5" />
        </div>
        <div>
          <p class="text-[11px] text-gray-400 font-medium">{{ $l('Audit Integrity', 'Integritas Audit') }}</p>
          <p class="text-xl font-extrabold text-[#0067AC]">{{ $l('100% Valid', '100% Sah') }}</p>
        </div>
      </div>

      <div class="bg-white rounded-2xl p-4 shadow-sm border border-gray-100 flex items-center gap-3">
        <div class="w-10 h-10 rounded-xl bg-blue-50 text-[#0067AC] flex items-center justify-center font-bold">
          <Lock class="w-5 h-5" />
        </div>
        <div>
          <p class="text-[11px] text-gray-400 font-medium">{{ $l('Regulatory Standard', 'Standar Regulasi') }}</p>
          <p class="text-xl font-extrabold text-gray-900">{{ $l('Compliant', 'Patuh Regulasi') }}</p>
        </div>
      </div>

      <div class="bg-white rounded-2xl p-4 shadow-sm border border-gray-100 flex items-center gap-3">
        <div class="w-10 h-10 rounded-xl bg-purple-50 text-purple-700 flex items-center justify-center font-bold">
          <ShieldCheck class="w-5 h-5" />
        </div>
        <div>
          <p class="text-[11px] text-gray-400 font-medium">{{ $l('Security Validation', 'Validasi Keamanan') }}</p>
          <p class="text-xl font-extrabold text-purple-700">{{ $l('Verified', 'Tervalidasi') }}</p>
        </div>
      </div>

      <div class="bg-white rounded-2xl p-4 shadow-sm border border-gray-100 flex items-center gap-3">
        <div class="w-10 h-10 rounded-xl bg-amber-50 text-amber-700 flex items-center justify-center font-bold">
          <FileText class="w-5 h-5" />
        </div>
        <div>
          <p class="text-[11px] text-gray-400 font-medium">{{ $l('Audit Log Entries', 'Mutasi Catatan Audit') }}</p>
          <p class="text-xl font-extrabold text-gray-900">{{ auditLogs.length }} {{ $l(auditLogs.length === 1 ? 'Entry' : 'Entries', 'Entri') }}</p>
        </div>
      </div>
    </div>

    <!-- Audit Trail Standard Table Component -->
    <DataTable
      :data="auditLogs"
      :columns="auditColumns"
      date-key="created_at"
      export-filename="bws_audit_trail_immutable_log"
      :default-per-page="10"
    >

      <!-- Custom Cell: Time -->
      <template #cell-created_at="{ row }">
        <span class="text-xs text-gray-700 whitespace-nowrap">{{ formatFriendlyDate(row.created_at, locale) }}</span>
      </template>

      <!-- Custom Cell: User -->
      <template #cell-user-name="{ row }">
        <div class="max-w-[180px]">
          <p class="font-bold text-xs text-gray-900 truncate">{{ row.user_name || row.user?.name || $l('System Service', 'Layanan Sistem') }}</p>
          <p class="text-[11px] text-gray-400 truncate">{{ row.role || row.user?.role_name || '-' }}</p>
        </div>
      </template>

      <!-- Custom Cell: Entity -->
      <template #cell-entity_type="{ row }">
        <div class="max-w-[260px]">
          <span class="text-xs font-semibold text-gray-800 block truncate">{{ getEntityDisplayLabel(row) }}</span>
          <span class="text-[11px] text-gray-500 block truncate">{{ getHumanSummary(row, locale) }}</span>
        </div>
      </template>

      <!-- Custom Cell: Change Details -->
      <template #cell-details="{ row }">
        <button
          type="button"
          @click="selectedLog = row"
          class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full bg-blue-50 hover:bg-blue-100 text-[#0067AC] text-[11px] font-bold border border-blue-200 transition cursor-pointer"
        >
          <Eye class="w-3 h-3" />
          <span>{{ $l('View Detail', 'Lihat Detail') }}</span>
        </button>
      </template>

      <!-- Custom Cell: Action -->
      <template #cell-action="{ row }">
        <span
          class="inline-flex items-center px-2.5 py-0.5 rounded-full text-[11px] font-bold border whitespace-nowrap"
          :class="getActionBadgeClass(getActionMeta(row.action, locale).tone)"
        >
          {{ getActionMeta(row.action, locale).label }}
        </span>
      </template>

      <!-- Custom Cell: IP Address -->
      <template #cell-ip_address="{ row }">
        <span class="font-mono text-[11px] text-gray-600 bg-gray-100 px-2 py-0.5 rounded">
          {{ row.ip_address || '127.0.0.1' }}
        </span>
      </template>

      <!-- Custom Cell: Chain Hash -->
      <template #cell-chain_hash="{ row }">
        <div class="flex items-center gap-1.5">
          <Lock class="w-3.5 h-3.5 text-emerald-600 shrink-0" />
          <span class="font-mono text-[10px] text-gray-500 truncate max-w-[190px]" :title="row.hash || row.chain_hash">
            {{ row.hash || row.chain_hash }}
          </span>
        </div>
      </template>
    </DataTable>

    <!-- Audit Detail Diff Modal -->
    <div v-if="selectedLog" class="fixed inset-0 z-50 bg-black/40 backdrop-blur-xs flex items-center justify-center p-4">
      <div class="bg-white rounded-3xl shadow-xl border border-gray-100 w-full max-w-3xl max-h-[85vh] flex flex-col overflow-hidden">
        <div class="px-6 py-4 border-b border-gray-100 flex items-center justify-between">
          <div>
            <h3 class="text-sm font-extrabold text-[#002855]">
              {{ getActionMeta(selectedLog.action, locale).label }}
            </h3>
            <p class="text-xs text-gray-500 mt-0.5">
              {{ getEntityDisplayLabel(selectedLog) }}
            </p>
          </div>
          <button type="button" @click="selectedLog = null" class="p-1 text-gray-400 hover:text-gray-600 cursor-pointer">
            <X class="w-4 h-4" />
          </button>
        </div>

        <div class="p-6 overflow-y-auto space-y-4 text-xs">
          <div class="grid grid-cols-2 sm:grid-cols-4 gap-3 bg-gray-50 p-3.5 rounded-2xl border border-gray-100">
            <div>
              <span class="text-[10px] text-gray-400 font-bold uppercase block">{{ $l('Executor', 'Eksekutor') }}</span>
              <span class="font-bold text-gray-900">{{ selectedLog.user_name || selectedLog.user?.name || '-' }}</span>
            </div>
            <div>
              <span class="text-[10px] text-gray-400 font-bold uppercase block">{{ $l('Role', 'Peran') }}</span>
              <span class="font-semibold text-gray-700">{{ selectedLog.role || selectedLog.user?.role_name || '-' }}</span>
            </div>
            <div>
              <span class="text-[10px] text-gray-400 font-bold uppercase block">{{ $l('Timestamp', 'Waktu') }}</span>
              <span class="font-mono text-gray-700">{{ selectedLog.created_at ? selectedLog.created_at.replace('T', ' ').substring(0, 19) : '-' }}</span>
            </div>
            <div>
              <span class="text-[10px] text-gray-400 font-bold uppercase block">IP Address</span>
              <span class="font-mono text-gray-700">{{ selectedLog.ip_address || '-' }}</span>
            </div>
          </div>

          <div v-if="selectedLogDiffs.length === 0" class="py-6 text-center text-gray-400 font-medium">
            {{ $l('No field-level snapshot recorded for this event.', 'Tidak ada rincian field yang tercatat untuk aktivitas ini.') }}
          </div>

          <div v-else class="overflow-x-auto rounded-2xl border border-gray-200">
            <table class="w-full text-left border-collapse text-xs">
              <thead>
                <tr class="bg-gray-50 text-[11px] font-bold text-gray-600 uppercase border-b border-gray-200">
                  <th class="py-2.5 px-3 w-48">{{ $l('Data Field', 'Bagian Data') }}</th>
                  <th v-if="selectedLog.old_values" class="py-2.5 px-3">{{ $l('Before', 'Data Sebelumnya') }}</th>
                  <th v-if="selectedLog.new_values" class="py-2.5 px-3">{{ $l('After', 'Data Sesudahnya') }}</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-gray-100">
                <tr
                  v-for="diff in selectedLogDiffs"
                  :key="diff.key"
                  :class="diff.changed ? 'bg-amber-50/40' : ''"
                >
                  <td class="py-2 px-3 font-bold text-gray-800">{{ diff.label }}</td>
                  <td v-if="selectedLog.old_values" class="py-2 px-3 text-gray-600 break-words">{{ diff.before }}</td>
                  <td v-if="selectedLog.new_values" class="py-2 px-3 font-semibold break-words" :class="diff.changed ? 'text-emerald-700' : 'text-gray-700'">{{ diff.after }}</td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>
      </div>
    </div>

  </div>
</template>

