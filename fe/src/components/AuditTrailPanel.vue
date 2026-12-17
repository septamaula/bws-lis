<script setup>
import { ref, computed, watch, onMounted } from 'vue'
import { History, Eye, RefreshCw, ChevronDown, Lock, X } from 'lucide-vue-next'
import apiClient from '@/api/client'
import DataTable from '@/components/DataTable.vue'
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
  entityTypes: {
    type: String,
    required: true
  },
  entityId: {
    type: [Number, String],
    default: null
  },
  title: {
    type: String,
    default: ''
  },
  limit: {
    type: Number,
    default: 100
  },
  defaultExpanded: {
    type: Boolean,
    default: false
  }
})

const loading = ref(false)
const logs = ref([])
const isExpanded = ref(props.defaultExpanded)
const selectedLog = ref(null)

async function fetchLogs() {
  loading.value = true
  try {
    const params = {
      entity_types: props.entityTypes,
      limit: props.limit
    }
    if (props.entityId) {
      params.entity_id = props.entityId
    }
    const { data } = await apiClient.get('/audit-logs', { params })
    logs.value = data.logs || []
  } catch (err) {
    console.error('Failed to load audit trail:', err)
  } finally {
    loading.value = false
  }
}

function toggleExpand() {
  isExpanded.value = !isExpanded.value
  if (isExpanded.value && logs.value.length === 0) {
    fetchLogs()
  }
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

const auditTableColumns = computed(() => [
  { key: 'time_label', label: l('Time', 'Waktu'), sortable: true },
  { key: 'actor_name', label: l('User', 'Dilakukan Oleh'), sortable: true },
  { key: 'activity_label', label: l('Activity', 'Aktivitas'), sortable: true },
  { key: 'summary_text', label: l('Summary', 'Keterangan Perubahan'), sortable: true }
])

const formattedLogs = computed(() =>
  (logs.value || []).map((log) => {
    const meta = getActionMeta(log.action, locale.value)
    return {
      id: log.id,
      created_at: log.created_at,
      time_label: formatFriendlyDate(log.created_at, locale.value),
      actor_name: log.user_name || log.user?.name || l('System', 'Sistem'),
      actor_role: log.role || log.user?.role_name || '-',
      activity_label: meta.label,
      activity_tone: meta.tone,
      entity_label: getEntityDisplayLabel(log),
      summary_text: getHumanSummary(log, locale.value),
      _raw: log
    }
  })
)

watch(() => [props.entityTypes, props.entityId], () => {
  if (isExpanded.value) {
    fetchLogs()
  } else {
    logs.value = []
  }
})

onMounted(() => {
  if (props.defaultExpanded) {
    fetchLogs()
  }
})

defineExpose({ refresh: fetchLogs })
</script>

<template>
  <div class="bg-white rounded-3xl border border-gray-100 shadow-2xs overflow-hidden">
    <!-- Header Bar -->
    <div
      @click="toggleExpand"
      class="px-5 py-4 flex items-center justify-between gap-3 cursor-pointer hover:bg-gray-50/70 transition select-none"
    >
      <div class="flex items-center gap-2.5">
        <div class="w-8 h-8 rounded-xl bg-blue-50 text-[#0067AC] flex items-center justify-center shrink-0">
          <History class="w-4 h-4" />
        </div>
        <div>
          <h3 class="text-xs font-extrabold text-[#002855]">
            {{ title || $l('Activity & Change History', 'Riwayat Aktivitas & Perubahan') }}
          </h3>
          <p class="text-[11px] text-gray-500">
            {{ $l('Track who added, updated, deleted, or approved data', 'Melihat siapa yang menambah, mengubah, menghapus, atau menyetujui data') }}
          </p>
        </div>
      </div>

      <div class="flex items-center gap-2 shrink-0">
        <span class="px-2.5 py-1 rounded-full bg-blue-50 text-[#0067AC] text-[11px] font-bold">
          {{ logs.length }} {{ $l('Records', 'Riwayat') }}
        </span>
        <button
          type="button"
          @click.stop="fetchLogs"
          class="p-1.5 rounded-lg hover:bg-gray-100 text-gray-500 transition cursor-pointer"
          :title="$l('Refresh History', 'Muat Ulang Riwayat')"
        >
          <RefreshCw class="w-3.5 h-3.5" :class="{ 'animate-spin': loading }" />
        </button>
        <ChevronDown
          class="w-4 h-4 text-gray-400 transition-transform duration-200"
          :class="{ 'rotate-180': isExpanded }"
        />
      </div>
    </div>

    <!-- Collapsible Table Body (Standard DataTable) -->
    <div v-if="isExpanded" class="border-t border-gray-100 p-4">
      <div v-if="loading && logs.length === 0" class="py-8 text-center text-xs text-gray-400 font-medium">
        {{ $l('Loading history...', 'Memuat riwayat aktivitas...') }}
      </div>

      <DataTable
        v-else
        :data="formattedLogs"
        :columns="auditTableColumns"
        date-key="created_at"
        export-filename="bws_riwayat_aktivitas"
        :show-search="true"
        :show-date-range="false"
        :show-export="true"
        :show-selection="false"
        :show-numbering="true"
        :default-per-page="10"
        :embedded="true"
      >
        <template #cell-time_label="{ row }">
          <span class="text-[11px] text-gray-600 whitespace-nowrap">{{ row.time_label }}</span>
        </template>

        <template #cell-actor_name="{ row }">
          <div class="whitespace-nowrap">
            <span class="font-bold text-gray-900">{{ row.actor_name }}</span>
            <span class="block text-[10px] text-gray-400">{{ row.actor_role }}</span>
          </div>
        </template>

        <template #cell-activity_label="{ row }">
          <div>
            <span
              class="inline-flex items-center px-2.5 py-0.5 rounded-full text-[11px] font-bold border whitespace-nowrap"
              :class="getActionBadgeClass(row.activity_tone)"
            >
              {{ row.activity_label }}
            </span>
            <span class="block text-[11px] text-gray-500 mt-0.5 truncate max-w-[240px]" :title="row.entity_label">
              {{ row.entity_label }}
            </span>
          </div>
        </template>

        <template #cell-summary_text="{ row }">
          <span class="text-xs text-gray-700 block truncate max-w-[360px]" :title="row.summary_text">
            {{ row.summary_text }}
          </span>
        </template>

        <template #action="{ row }">
          <button
            type="button"
            @click="selectedLog = row._raw"
            class="inline-flex items-center gap-1 px-3 py-1 rounded-full bg-blue-50 hover:bg-blue-100 text-[#0067AC] text-[11px] font-bold border border-blue-200 transition cursor-pointer"
          >
            <Eye class="w-3 h-3" />
            <span>{{ $l('View Detail', 'Lihat Detail') }}</span>
          </button>
        </template>
      </DataTable>
    </div>

    <!-- Human-Friendly Diff Modal -->
    <div v-if="selectedLog" class="fixed inset-0 z-50 bg-black/40 backdrop-blur-xs flex items-center justify-center p-4">
      <div class="bg-white rounded-3xl shadow-xl border border-gray-100 w-full max-w-3xl max-h-[85vh] flex flex-col overflow-hidden">
        <div class="px-6 py-4 border-b border-gray-100 flex items-center justify-between">
          <div>
            <h3 class="text-sm font-extrabold text-[#002855] flex items-center gap-2">
              <span>{{ getActionMeta(selectedLog.action, locale).label }}</span>
              <Lock class="w-3.5 h-3.5 text-emerald-600" />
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
          <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 bg-gray-50 p-3.5 rounded-2xl border border-gray-100">
            <div>
              <span class="text-[10px] text-gray-400 font-bold uppercase block">{{ $l('Done By', 'Dilakukan Oleh') }}</span>
              <span class="font-bold text-gray-900">{{ selectedLog.user_name || selectedLog.user?.name || '-' }}</span>
              <span class="block text-[11px] text-gray-500">{{ selectedLog.role || selectedLog.user?.role_name || '-' }}</span>
            </div>
            <div>
              <span class="text-[10px] text-gray-400 font-bold uppercase block">{{ $l('Time', 'Waktu') }}</span>
              <span class="font-semibold text-gray-800">{{ formatFriendlyDate(selectedLog.created_at, locale) }}</span>
            </div>
            <div>
              <span class="text-[10px] text-gray-400 font-bold uppercase block">{{ $l('Device / IP', 'Perangkat / IP') }}</span>
              <span class="font-mono text-gray-700">{{ selectedLog.ip_address || '-' }}</span>
            </div>
          </div>

          <div v-if="selectedLogDiffs.length === 0" class="py-6 text-center text-gray-400 font-medium">
            {{ $l('No detailed field changes recorded for this activity.', 'Tidak ada rincian kolom yang berubah pada aktivitas ini.') }}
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
                  :class="diff.changed ? 'bg-amber-50/30' : ''"
                >
                  <td class="py-2.5 px-3 font-bold text-gray-800">{{ diff.label }}</td>
                  <td v-if="selectedLog.old_values" class="py-2.5 px-3 text-gray-600 break-words">{{ diff.before }}</td>
                  <td v-if="selectedLog.new_values" class="py-2.5 px-3 font-semibold break-words" :class="diff.changed ? 'text-emerald-700' : 'text-gray-700'">{{ diff.after }}</td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>
