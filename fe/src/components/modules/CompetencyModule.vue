<script setup>
import { ref, computed, defineAsyncComponent } from 'vue'
import {
  LayoutDashboard,
  BookOpen,
  Users,
  Award
} from 'lucide-vue-next'
const CompetencyDashboardTab = defineAsyncComponent(() => import('./competency/CompetencyDashboardTab.vue'))
const CompetencyDictionaryTab = defineAsyncComponent(() => import('./competency/CompetencyDictionaryTab.vue'))
const CompetencyEmployeeTab = defineAsyncComponent(() => import('./competency/CompetencyEmployeeTab.vue'))
const CompetencyMasterModule = defineAsyncComponent(() => import('./CompetencyMasterModule.vue'))
import { useI18n } from '@/i18n'

const { l } = useI18n()

const props = defineProps({
  viewMode: {
    type: String,
    default: 'dashboard' // 'dashboard' | 'dictionary' | 'employees' | 'master'
  }
})

const emit = defineEmits(['update:viewMode'])

const activeTab = computed({
  get: () => props.viewMode || 'dashboard',
  set: (val) => emit('update:viewMode', val)
})

const selectedJabatan = ref('')
const selectedKaryawanId = ref(null)

function handleOpenDictionary(jabatan) {
  selectedJabatan.value = jabatan || ''
  activeTab.value = 'dictionary'
}

function handleOpenEmployee(karyawanId) {
  selectedKaryawanId.value = karyawanId || null
  activeTab.value = 'employees'
}
</script>

<template>
  <div class="space-y-6">
    <!-- Standard Sub-Navigation Pill Tabs (Consistent with BWS LIS UI/UX) -->
    <div class="flex flex-wrap items-center gap-1.5 p-1.5 bg-white border border-gray-200/80 rounded-2xl shadow-2xs w-fit">
      <button
        type="button"
        @click="activeTab = 'dashboard'"
        class="px-4 py-2 rounded-xl text-xs font-bold transition flex items-center gap-2 cursor-pointer"
        :class="activeTab === 'dashboard' ? 'bg-[#0067AC] text-white shadow-xs' : 'text-gray-600 hover:bg-gray-50 hover:text-gray-900'"
      >
        <LayoutDashboard class="w-3.5 h-3.5" />
        <span>{{ $l('Competency Dashboard', 'Dashboard Kompetensi') }}</span>
      </button>

      <button
        type="button"
        @click="activeTab = 'dictionary'"
        class="px-4 py-2 rounded-xl text-xs font-bold transition flex items-center gap-2 cursor-pointer"
        :class="activeTab === 'dictionary' ? 'bg-[#0067AC] text-white shadow-xs' : 'text-gray-600 hover:bg-gray-50 hover:text-gray-900'"
      >
        <BookOpen class="w-3.5 h-3.5" />
        <span>{{ $l('Competency Dictionary (By Position)', 'Kamus Kompetensi (Jabatan)') }}</span>
      </button>

      <button
        type="button"
        @click="activeTab = 'employees'"
        class="px-4 py-2 rounded-xl text-xs font-bold transition flex items-center gap-2 cursor-pointer"
        :class="activeTab === 'employees' ? 'bg-[#0067AC] text-white shadow-xs' : 'text-gray-600 hover:bg-gray-50 hover:text-gray-900'"
      >
        <Users class="w-3.5 h-3.5" />
        <span>{{ $l('Employee Competencies', 'Kompetensi Karyawan') }}</span>
      </button>

      <button
        type="button"
        @click="activeTab = 'master'"
        class="px-4 py-2 rounded-xl text-xs font-bold transition flex items-center gap-2 cursor-pointer"
        :class="activeTab === 'master' ? 'bg-[#0067AC] text-white shadow-xs' : 'text-gray-600 hover:bg-gray-50 hover:text-gray-900'"
      >
        <Award class="w-3.5 h-3.5" />
        <span>{{ $l('Master Competencies', 'Master Kompetensi') }}</span>
      </button>
    </div>

    <CompetencyDashboardTab
      v-if="activeTab === 'dashboard'"
      @open-dictionary="handleOpenDictionary"
      @open-employee="handleOpenEmployee"
    />

    <CompetencyDictionaryTab
      v-else-if="activeTab === 'dictionary'"
      :initial-jabatan="selectedJabatan"
    />

    <CompetencyEmployeeTab
      v-else-if="activeTab === 'employees'"
      :initial-karyawan-id="selectedKaryawanId"
    />

    <CompetencyMasterModule
      v-else-if="activeTab === 'master'"
      :embedded="true"
      @back="activeTab = 'dashboard'"
    />
  </div>
</template>
