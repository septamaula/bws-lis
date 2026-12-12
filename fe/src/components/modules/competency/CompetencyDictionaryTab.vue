<script setup>
import { ref, computed, watch, onMounted } from 'vue'
import {
  Briefcase,
  Award,
  Plus,
  Trash2,
  Save,
  Search,
  CheckCircle2,
  AlertCircle,
  X,
  Users
} from 'lucide-vue-next'
import apiClient from '@/api/client'
import AppSearchableSelect from '@/components/AppSearchableSelect.vue'
import { useI18n } from '@/i18n'
import { useConfirm } from '@/composables/useConfirm'

const { l } = useI18n()
const { confirmAction } = useConfirm()

const props = defineProps({
  initialJabatan: {
    type: String,
    default: ''
  }
})

const loading = ref(true)
const saving = ref(false)
const feedback = ref({ type: '', message: '' })

const positions = ref([])
const activeCompetencies = ref([])
const stats = ref({ total_positions: 0, mapped_positions: 0, total_mappings: 0 })

const searchPosition = ref('')
const selectedJabatan = ref('')
const editingItems = ref([]) // [{ competency_id, code, name, cluster, required_level, is_mandatory, notes }]
const pickerCompId = ref('')

const levelOptions = [
  { value: 1, label: 'Level 1 - Dasar' },
  { value: 2, label: 'Level 2 - Menengah' },
  { value: 3, label: 'Level 3 - Lanjutan' },
  { value: 4, label: 'Level 4 - Ahli' }
]

async function fetchDictionary() {
  loading.value = true
  try {
    const { data } = await apiClient.get('/competencies/dictionary')
    positions.value = data.positions || []
    activeCompetencies.value = data.active_competencies || []
    stats.value = data.stats || stats.value

    if (props.initialJabatan && positions.value.some(p => p.jabatan === props.initialJabatan)) {
      selectPosition(props.initialJabatan)
    } else if (selectedJabatan.value && positions.value.some(p => p.jabatan === selectedJabatan.value)) {
      selectPosition(selectedJabatan.value)
    } else if (positions.value.length > 0) {
      // Pick first position that has mappings, or simply the first position
      const firstMapped = positions.value.find(p => p.competency_count > 0) || positions.value[0]
      selectPosition(firstMapped.jabatan)
    }
  } catch (err) {
    feedback.value = {
      type: 'error',
      message: err.response?.data?.message || l('Failed to load competency dictionary.', 'Gagal memuat kamus kompetensi jabatan.')
    }
  } finally {
    loading.value = false
  }
}

function selectPosition(jab) {
  selectedJabatan.value = jab
  const pos = positions.value.find(p => p.jabatan === jab)
  editingItems.value = (pos?.items || []).map(it => ({
    competency_id: it.competency_id,
    code: it.code,
    name: it.name,
    cluster: it.cluster,
    required_level: Number(it.required_level || 1),
    is_mandatory: it.is_mandatory !== false,
    notes: it.notes || ''
  }))
}

watch(
  () => props.initialJabatan,
  (val) => {
    if (val && positions.value.some(p => p.jabatan === val)) {
      selectPosition(val)
    }
  }
)

const filteredPositions = computed(() => {
  const q = searchPosition.value.trim().toLowerCase()
  if (!q) return positions.value
  return positions.value.filter(p => p.jabatan.toLowerCase().includes(q))
})

const selectedPositionObj = computed(() =>
  positions.value.find(p => p.jabatan === selectedJabatan.value) || null
)

const competencyPickerOptions = computed(() =>
  activeCompetencies.value
    .filter(c => !editingItems.value.some(it => Number(it.competency_id) === Number(c.id)))
    .map(c => ({
      value: c.id,
      label: `[${c.code}] ${c.name} (${c.level_label || 'Level ' + c.level})`
    }))
)

function onAddCompetency(compId) {
  if (!compId) return
  const comp = activeCompetencies.value.find(c => Number(c.id) === Number(compId))
  if (!comp) return
  if (!editingItems.value.some(it => Number(it.competency_id) === Number(comp.id))) {
    editingItems.value.push({
      competency_id: comp.id,
      code: comp.code,
      name: comp.name,
      cluster: comp.cluster,
      required_level: Number(comp.level || 1),
      is_mandatory: true,
      notes: ''
    })
  }
  pickerCompId.value = ''
}

function removeEditingItem(idx) {
  editingItems.value.splice(idx, 1)
}

async function savePositionDictionary() {
  if (!selectedJabatan.value) return
  const ok = await confirmAction({
    title: l('Save Position Competency?', 'Simpan Kamus Kompetensi Jabatan?'),
    message: l('Are you sure you want to save this position competency requirement?', 'Apakah Anda yakin ingin menyimpan standar kompetensi jabatan ini?'),
    confirmText: l('Yes, Save', 'Ya, Simpan')
  })
  if (!ok) return
  saving.value = true
  feedback.value = { type: '', message: '' }

  try {
    const { data } = await apiClient.put('/competencies/dictionary/sync-position', {
      jabatan: selectedJabatan.value,
      items: editingItems.value.map(it => ({
        competency_id: it.competency_id,
        required_level: Number(it.required_level || 1),
        is_mandatory: !!it.is_mandatory,
        notes: it.notes || null
      }))
    })
    feedback.value = {
      type: 'success',
      message: data.message || l('Position competency dictionary saved.', 'Kamus kompetensi jabatan berhasil disimpan.')
    }
    await fetchDictionary()
  } catch (err) {
    feedback.value = {
      type: 'error',
      message: err.response?.data?.message || l('Failed to save position dictionary.', 'Gagal menyimpan kamus kompetensi jabatan.')
    }
  } finally {
    saving.value = false
  }
}

onMounted(() => {
  fetchDictionary()
})
</script>

<template>
  <div class="space-y-6">
    <!-- Feedback Banner -->
    <div
      v-if="feedback.message"
      class="p-4 rounded-2xl text-xs font-semibold flex items-center justify-between border shadow-2xs"
      :class="feedback.type === 'error' ? 'bg-rose-50 text-rose-800 border-rose-200' : 'bg-emerald-50 text-emerald-800 border-emerald-200'"
    >
      <div class="flex items-center gap-2">
        <AlertCircle v-if="feedback.type === 'error'" class="w-4 h-4 shrink-0" />
        <CheckCircle2 v-else class="w-4 h-4 shrink-0" />
        <span>{{ feedback.message }}</span>
      </div>
      <button @click="feedback = { type: '', message: '' }" class="cursor-pointer"><X class="w-4 h-4" /></button>
    </div>

    <!-- Stats Strip -->
    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
      <div class="bg-white rounded-2xl p-4 border border-gray-100 shadow-2xs flex items-center gap-3.5">
        <div class="w-10 h-10 rounded-xl bg-[#EBF4FC] text-[#0067AC] flex items-center justify-center shrink-0">
          <Briefcase class="w-5 h-5" />
        </div>
        <div>
          <p class="text-[11px] font-semibold text-gray-500 uppercase">{{ $l('Total Job Positions', 'Total Jabatan') }}</p>
          <p class="text-xl font-extrabold text-gray-900 font-mono">{{ stats.total_positions }}</p>
        </div>
      </div>

      <div class="bg-white rounded-2xl p-4 border border-gray-100 shadow-2xs flex items-center gap-3.5">
        <div class="w-10 h-10 rounded-xl bg-emerald-50 text-emerald-600 flex items-center justify-center shrink-0">
          <CheckCircle2 class="w-5 h-5" />
        </div>
        <div>
          <p class="text-[11px] font-semibold text-gray-500 uppercase">{{ $l('Mapped Roles', 'Jabatan Terpetakan') }}</p>
          <p class="text-xl font-extrabold text-emerald-700 font-mono">{{ stats.mapped_positions }}</p>
        </div>
      </div>

      <div class="bg-white rounded-2xl p-4 border border-gray-100 shadow-2xs flex items-center gap-3.5">
        <div class="w-10 h-10 rounded-xl bg-indigo-50 text-indigo-600 flex items-center justify-center shrink-0">
          <Award class="w-5 h-5" />
        </div>
        <div>
          <p class="text-[11px] font-semibold text-gray-500 uppercase">{{ $l('Total Role-Competency Rules', 'Total Pemetaan Standar') }}</p>
          <p class="text-xl font-extrabold text-gray-900 font-mono">{{ stats.total_mappings }}</p>
        </div>
      </div>
    </div>

    <!-- Master-Detail Split Layout -->
    <div v-if="loading" class="bg-white rounded-3xl p-10 text-center text-xs text-gray-500 border border-gray-100">
      {{ $l('Loading position competency dictionary...', 'Memuat kamus kompetensi per jabatan...') }}
    </div>

    <div v-else class="grid grid-cols-1 lg:grid-cols-12 gap-6 items-start">
      <!-- Left: Position Selector -->
      <div class="lg:col-span-4 bg-white rounded-3xl border border-gray-200/80 shadow-xs overflow-hidden">
        <div class="p-4 border-b border-gray-100 space-y-2.5">
          <h3 class="text-xs font-extrabold uppercase tracking-wider text-gray-800">
            {{ $l('Job Positions (Master Employees)', 'Daftar Jabatan (Master Karyawan)') }}
          </h3>
          <div class="relative">
            <Search class="w-3.5 h-3.5 text-gray-400 absolute left-3 top-1/2 -translate-y-1/2" />
            <input
              v-model="searchPosition"
              type="text"
              :placeholder="$l('Filter position...', 'Cari jabatan...')"
              class="w-full pl-8 pr-3 py-2 rounded-xl bg-gray-50 border border-gray-200 text-xs focus:bg-white focus:border-[#0067AC] focus:outline-none"
            />
          </div>
        </div>

        <div class="max-h-[540px] overflow-y-auto divide-y divide-gray-100">
          <button
            v-for="pos in filteredPositions"
            :key="pos.jabatan"
            type="button"
            @click="selectPosition(pos.jabatan)"
            class="w-full text-left px-4 py-3 transition flex items-center justify-between gap-2 cursor-pointer"
            :class="selectedJabatan === pos.jabatan ? 'bg-[#EBF4FC] border-l-4 border-l-[#0067AC]' : 'hover:bg-gray-50'"
          >
            <div class="min-w-0">
              <p class="text-xs font-bold truncate" :class="selectedJabatan === pos.jabatan ? 'text-[#002855]' : 'text-gray-900'">
                {{ pos.jabatan }}
              </p>
              <p class="text-[10px] text-gray-500 flex items-center gap-1 mt-0.5">
                <Users class="w-3 h-3" />
                <span>{{ pos.employee_count }} {{ $l('Employees', 'Pegawai') }}</span>
              </p>
            </div>
            <span
              class="px-2 py-0.5 rounded-full text-[10px] font-bold font-mono shrink-0 border"
              :class="pos.competency_count > 0 ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : 'bg-gray-100 text-gray-500 border-gray-200'"
            >
              {{ pos.competency_count }} KMP
            </span>
          </button>
        </div>
      </div>

      <!-- Right: Position Required Competencies Editor -->
      <div class="lg:col-span-8 bg-white rounded-3xl border border-gray-200/80 shadow-xs overflow-hidden">
        <div class="p-5 sm:p-6 border-b border-gray-100 flex flex-col sm:flex-row sm:items-center justify-between gap-3 bg-[#F8FAFC]">
          <div>
            <span class="text-[10px] font-bold uppercase tracking-wider text-[#0067AC]">
              {{ $l('Required Competency Standards for Position', 'Standar Kompetensi Wajib Jabatan') }}
            </span>
            <h3 class="text-base font-extrabold text-gray-900 mt-0.5">{{ selectedJabatan || '-' }}</h3>
            <p class="text-xs text-gray-500 mt-0.5">
              {{ selectedPositionObj?.employee_count || 0 }} {{ $l('active employees hold this position', 'karyawan aktif menduduki jabatan ini') }}
            </p>
          </div>

          <button
            type="button"
            :disabled="saving || !selectedJabatan"
            @click="savePositionDictionary"
            class="px-5 py-2.5 rounded-full bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold flex items-center gap-1.5 shadow-sm disabled:opacity-50 cursor-pointer self-start sm:self-center"
          >
            <Save class="w-4 h-4" />
            <span>{{ saving ? $l('Saving...', 'Menyimpan...') : $l('Save Dictionary', 'Simpan Standar Jabatan') }}</span>
          </button>
        </div>

        <div class="p-5 sm:p-6 space-y-5">
          <!-- Add Competency Picker -->
          <div class="bg-blue-50/50 p-4 rounded-2xl border border-blue-100 space-y-2">
            <label class="block text-xs font-bold text-[#002855]">
              {{ $l('Add Competency to Position Standard', 'Tambahkan Kompetensi ke Jabatan Ini') }}
            </label>
            <AppSearchableSelect
              :model-value="pickerCompId"
              :options="competencyPickerOptions"
              :placeholder="$l('-- Select competency from Master Competencies --', '-- Pilih kompetensi dari Master Kompetensi --')"
              :search-placeholder="$l('Search code or competency name...', 'Cari kode atau nama kompetensi...')"
              input-class="bg-white border-blue-200 text-xs font-semibold text-gray-900 py-2"
              @update:model-value="onAddCompetency"
            />
          </div>

          <!-- Required Competencies List -->
          <div class="overflow-x-auto rounded-2xl border border-gray-200">
            <table class="w-full text-left border-collapse text-xs">
              <thead class="bg-gray-50 text-[11px] font-bold text-gray-600 uppercase border-b border-gray-200">
                <tr>
                  <th class="py-3 px-3 w-12 text-center">No</th>
                  <th class="py-3 px-3">{{ $l('Competency', 'Kompetensi') }}</th>
                  <th class="py-3 px-3 w-48">{{ $l('Required Level', 'Level Target Minimum') }}</th>
                  <th class="py-3 px-3 w-28 text-center">{{ $l('Mandatory', 'Wajib') }}</th>
                  <th class="py-3 px-3 w-16 text-center">{{ $l('Remove', 'Hapus') }}</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-gray-100">
                <tr v-if="editingItems.length === 0">
                  <td colspan="5" class="py-8 text-center text-gray-400">
                    {{ $l('No competencies assigned to this position yet. Select from the dropdown above.', 'Belum ada kompetensi ditetapkan untuk jabatan ini. Pilih dari dropdown di atas.') }}
                  </td>
                </tr>
                <tr v-for="(item, idx) in editingItems" :key="item.competency_id" class="hover:bg-blue-50/15">
                  <td class="py-3 px-3 text-center font-mono text-gray-400">{{ idx + 1 }}</td>
                  <td class="py-3 px-3">
                    <span class="font-mono text-[11px] font-bold text-[#0067AC]">{{ item.code }}</span>
                    <p class="font-bold text-gray-900">{{ item.name }}</p>
                    <input
                      v-model="item.notes"
                      type="text"
                      :placeholder="$l('Optional standard notes...', 'Catatan standar kompetensi (opsional)...')"
                      class="mt-1.5 w-full bg-gray-50 border border-gray-200 rounded-lg px-2.5 py-1 text-[11px] text-gray-700 focus:bg-white focus:border-[#0067AC] focus:outline-none"
                    />
                  </td>
                  <td class="py-3 px-3">
                    <select
                      v-model.number="item.required_level"
                      class="w-full px-3 py-1.5 rounded-xl border border-gray-300 font-semibold text-gray-900 bg-white focus:border-[#0067AC] focus:outline-none"
                    >
                      <option v-for="lvl in levelOptions" :key="lvl.value" :value="lvl.value">{{ lvl.label }}</option>
                    </select>
                  </td>
                  <td class="py-3 px-3 text-center">
                    <input
                      v-model="item.is_mandatory"
                      type="checkbox"
                      class="rounded border-gray-300 text-[#0067AC] focus:ring-[#0067AC]"
                    />
                  </td>
                  <td class="py-3 px-3 text-center">
                    <button
                      type="button"
                      @click="removeEditingItem(idx)"
                      class="p-1.5 rounded-lg text-gray-400 hover:text-rose-600 hover:bg-rose-50 cursor-pointer"
                    >
                      <Trash2 class="w-4 h-4" />
                    </button>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>
