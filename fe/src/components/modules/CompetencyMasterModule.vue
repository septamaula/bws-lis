<script setup>
import { ref, computed, onMounted } from 'vue'
import {
  Award,
  Plus,
  Edit2,
  Trash2,
  Search,
  CheckCircle2,
  AlertCircle,
  X,
  Save,
  Power,
  Layers
} from 'lucide-vue-next'
import apiClient from '@/api/client'
import SubpageHeader from '@/components/SubpageHeader.vue'
import AppSearchableSelect from '@/components/AppSearchableSelect.vue'
import AuditTrailPanel from '@/components/AuditTrailPanel.vue'
import { useI18n } from '@/i18n'
import { useConfirm } from '@/composables/useConfirm'

const { l } = useI18n()
const { confirmAction } = useConfirm()
const props = defineProps({
  embedded: {
    type: Boolean,
    default: false
  }
})
const emit = defineEmits(['back'])

const loading = ref(true)
const feedbackMsg = ref('')
const feedbackType = ref('success')

const competencies = ref([])
const stats = ref({ total: 0, active: 0, inactive: 0 })

const searchQuery = ref('')
const selectedLevelFilter = ref('ALL')
const selectedStatusFilter = ref('ALL')

const showModal = ref(false)
const editingItem = ref(null)
const isSubmitting = ref(false)
const togglingId = ref(null)

const levelOptions = [
  { value: 1, label: 'Level 1 - Dasar' },
  { value: 2, label: 'Level 2 - Menengah' },
  { value: 3, label: 'Level 3 - Lanjutan' },
  { value: 4, label: 'Level 4 - Ahli' }
]

const clusterSuggestions = [
  'Teknologi Informasi',
  'Operasional & Layanan',
  'Kredit & Pembiayaan',
  'Risiko & Kepatuhan',
  'Kepemimpinan',
  'Treasury & Internasional'
]

const form = ref({
  code: '',
  name: '',
  level: 1,
  cluster: '',
  description: '',
  is_active: true
})

const showDeleteModal = ref(false)
const itemToDelete = ref(null)
const isDeleting = ref(false)

async function fetchData() {
  loading.value = true
  try {
    const { data } = await apiClient.get('/competencies')
    competencies.value = data.competencies || []
    if (data.stats) {
      stats.value = data.stats
    }
  } catch (err) {
    feedbackType.value = 'error'
    feedbackMsg.value = err.response?.data?.message || l('Failed to load Competency master data.', 'Gagal memuat data master Kompetensi.')
  } finally {
    loading.value = false
  }
}

onMounted(() => {
  fetchData()
})

const filteredList = computed(() => {
  return competencies.value.filter(item => {
    if (selectedLevelFilter.value !== 'ALL' && Number(item.level) !== Number(selectedLevelFilter.value)) {
      return false
    }
    if (selectedStatusFilter.value === 'ACTIVE' && !item.is_active) return false
    if (selectedStatusFilter.value === 'INACTIVE' && item.is_active) return false

    if (!searchQuery.value.trim()) return true
    const q = searchQuery.value.toLowerCase()
    return (
      item.name?.toLowerCase().includes(q) ||
      item.code?.toLowerCase().includes(q) ||
      item.cluster?.toLowerCase().includes(q) ||
      item.level_label?.toLowerCase().includes(q) ||
      item.description?.toLowerCase().includes(q)
    )
  })
})

function levelBadgeClass(level) {
  switch (Number(level)) {
    case 1: return 'bg-sky-50 text-sky-700 border-sky-200'
    case 2: return 'bg-emerald-50 text-emerald-700 border-emerald-200'
    case 3: return 'bg-amber-50 text-amber-800 border-amber-200'
    case 4: return 'bg-purple-50 text-purple-800 border-purple-200'
    default: return 'bg-gray-50 text-gray-700 border-gray-200'
  }
}

function openCreateModal() {
  editingItem.value = null
  const nextNum = String(competencies.value.length + 1).padStart(3, '0')
  form.value = {
    code: `KMP-${nextNum}`,
    name: '',
    level: 1,
    cluster: clusterSuggestions[0],
    description: '',
    is_active: true
  }
  showModal.value = true
}

function openEditModal(item) {
  editingItem.value = item
  form.value = {
    code: item.code || '',
    name: item.name || '',
    level: Number(item.level || 1),
    cluster: item.cluster || '',
    description: item.description || '',
    is_active: item.is_active !== false
  }
  showModal.value = true
}

async function handleSave() {
  if (!form.value.code?.trim() || !form.value.name?.trim()) {
    feedbackType.value = 'error'
    feedbackMsg.value = l('Competency code and name are required.', 'Kode dan nama kompetensi wajib diisi.')
    return
  }

  const ok = await confirmAction({
    title: editingItem.value ? l('Update Competency?', 'Perbarui Kompetensi?') : l('Save Competency?', 'Simpan Kompetensi?'),
    message: l(`Are you sure you want to save competency "${form.value.name.trim()}"?`, `Apakah Anda yakin ingin menyimpan kompetensi "${form.value.name.trim()}"?`),
    confirmText: l('Yes, Save', 'Ya, Simpan'),
    variant: 'primary'
  })
  if (!ok) return

  isSubmitting.value = true
  feedbackMsg.value = ''

  try {
    const levelObj = levelOptions.find(o => o.value === Number(form.value.level))
    const payload = {
      code: form.value.code.trim(),
      name: form.value.name.trim(),
      level: Number(form.value.level),
      level_label: levelObj?.label || `Level ${form.value.level}`,
      cluster: form.value.cluster?.trim() || null,
      description: form.value.description?.trim() || null,
      is_active: !!form.value.is_active
    }

    if (editingItem.value) {
      await apiClient.put(`/competencies/${editingItem.value.id}`, payload)
      feedbackMsg.value = l('Competency updated successfully.', 'Data kompetensi berhasil diperbarui.')
    } else {
      await apiClient.post('/competencies', payload)
      feedbackMsg.value = l('New competency added successfully.', 'Kompetensi baru berhasil ditambahkan.')
    }
    feedbackType.value = 'success'
    showModal.value = false
    await fetchData()
  } catch (err) {
    feedbackType.value = 'error'
    feedbackMsg.value = err.response?.data?.message || l('Failed to save competency.', 'Gagal menyimpan data kompetensi.')
  } finally {
    isSubmitting.value = false
  }
}

async function handleToggleStatus(item) {
  togglingId.value = item.id
  try {
    const { data } = await apiClient.patch(`/competencies/${item.id}/toggle-status`)
    feedbackType.value = 'success'
    feedbackMsg.value = data.message || l('Competency status updated.', 'Status kompetensi berhasil diubah.')
    await fetchData()
  } catch (err) {
    feedbackType.value = 'error'
    feedbackMsg.value = err.response?.data?.message || l('Failed to toggle competency status.', 'Gagal mengubah status kompetensi.')
  } finally {
    togglingId.value = null
  }
}

function confirmDelete(item) {
  itemToDelete.value = item
  showDeleteModal.value = true
}

async function handleDelete() {
  if (!itemToDelete.value) return
  isDeleting.value = true
  try {
    await apiClient.delete(`/competencies/${itemToDelete.value.id}`)
    feedbackType.value = 'success'
    feedbackMsg.value = l('Competency deleted successfully.', 'Kompetensi berhasil dihapus.')
    showDeleteModal.value = false
    itemToDelete.value = null
    await fetchData()
  } catch (err) {
    feedbackType.value = 'error'
    feedbackMsg.value = err.response?.data?.message || l('Failed to delete competency.', 'Gagal menghapus kompetensi.')
  } finally {
    isDeleting.value = false
  }
}
</script>

<template>
  <div class="space-y-6 w-full pb-12">
    <SubpageHeader
      v-if="!embedded"
      :back-label="$l('Back to Program Directory', 'Kembali ke Daftar Program')"
      :title="$l('Master Competencies & Proficiency Levels', 'Master Kompetensi & Level Kemahiran')"
      :subtitle="$l('Manage competency catalog and proficiency levels (Level 1 - 4) linked to training programs', 'Kelola katalog kompetensi beserta level kemahiran (Level 1 - 4) untuk dipetakan pada program pelatihan')"
      :badge="$l('Competency Master Data', 'Master Data Kompetensi')"
      @back="emit('back')"
    >
      <template #actions>
        <button
          @click="openCreateModal"
          class="bg-[#0067AC] hover:bg-[#00528c] text-white px-4 py-2 rounded-full text-xs font-bold flex items-center gap-1.5 shadow-xs transition cursor-pointer"
        >
          <Plus class="w-3.5 h-3.5" />
          <span>{{ $l('Add Competency', 'Tambah Kompetensi') }}</span>
        </button>
      </template>
    </SubpageHeader>

    <div v-else class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 bg-white rounded-3xl p-5 border border-gray-200/80 shadow-2xs">
      <div>
        <h3 class="text-sm font-extrabold text-gray-900">{{ $l('Competency Catalog & Proficiency Levels', 'Master Katalog Kompetensi & Level') }}</h3>
        <p class="text-xs text-gray-500 mt-0.5">{{ $l('Define competency items and proficiency levels (Level 1 - 4) used across Position Dictionary, Employees, and Training Programs.', 'Kelola daftar kompetensi dan level kemahiran (Level 1 - 4) sebagai acuan Kamus Jabatan, Karyawan, dan Program Pelatihan.') }}</p>
      </div>
      <button
        @click="openCreateModal"
        class="bg-[#0067AC] hover:bg-[#00528c] text-white px-4 py-2 rounded-full text-xs font-bold flex items-center gap-1.5 shadow-xs transition cursor-pointer shrink-0 self-start sm:self-center"
      >
        <Plus class="w-3.5 h-3.5" />
        <span>{{ $l('Add Competency', 'Tambah Kompetensi') }}</span>
      </button>
    </div>

    <!-- Feedback Banner -->
    <div
      v-if="feedbackMsg"
      class="p-4 rounded-2xl text-xs font-semibold flex items-center justify-between border shadow-2xs"
      :class="feedbackType === 'error' ? 'bg-rose-50 text-rose-800 border-rose-200' : 'bg-emerald-50 text-emerald-800 border-emerald-200'"
    >
      <div class="flex items-center gap-2">
        <AlertCircle v-if="feedbackType === 'error'" class="w-4 h-4 shrink-0" />
        <CheckCircle2 v-else class="w-4 h-4 shrink-0" />
        <span>{{ feedbackMsg }}</span>
      </div>
      <button @click="feedbackMsg = ''" class="hover:opacity-75 cursor-pointer">
        <X class="w-4 h-4" />
      </button>
    </div>

    <!-- Stats Cards -->
    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
      <div class="bg-white rounded-2xl p-4 border border-gray-100 shadow-2xs flex items-center gap-3.5">
        <div class="w-10 h-10 rounded-xl bg-[#EBF4FC] text-[#0067AC] flex items-center justify-center shrink-0">
          <Award class="w-5 h-5" />
        </div>
        <div>
          <p class="text-[11px] font-semibold text-gray-500 uppercase">{{ $l('Total Competencies', 'Total Kompetensi') }}</p>
          <p class="text-xl font-extrabold text-gray-900 font-mono">{{ stats.total }}</p>
        </div>
      </div>
      <div class="bg-white rounded-2xl p-4 border border-gray-100 shadow-2xs flex items-center gap-3.5">
        <div class="w-10 h-10 rounded-xl bg-emerald-50 text-emerald-600 flex items-center justify-center shrink-0">
          <CheckCircle2 class="w-5 h-5" />
        </div>
        <div>
          <p class="text-[11px] font-semibold text-gray-500 uppercase">{{ $l('Active Competencies', 'Kompetensi Aktif') }}</p>
          <p class="text-xl font-extrabold text-emerald-700 font-mono">{{ stats.active }}</p>
        </div>
      </div>
      <div class="bg-white rounded-2xl p-4 border border-gray-100 shadow-2xs flex items-center gap-3.5">
        <div class="w-10 h-10 rounded-xl bg-slate-100 text-slate-600 flex items-center justify-center shrink-0">
          <Layers class="w-5 h-5" />
        </div>
        <div>
          <p class="text-[11px] font-semibold text-gray-500 uppercase">{{ $l('Proficiency Scale', 'Skala Level') }}</p>
          <p class="text-sm font-bold text-gray-900">{{ $l('Level 1 (Basic) — Level 4 (Expert)', 'Level 1 (Dasar) — Level 4 (Ahli)') }}</p>
        </div>
      </div>
    </div>

    <!-- Table Container -->
    <div class="bg-white rounded-3xl border border-gray-200/80 shadow-xs overflow-hidden">
      <div class="p-4 sm:p-5 border-b border-gray-100 flex flex-col md:flex-row md:items-center justify-between gap-3">
        <div class="flex flex-wrap items-center gap-2.5 flex-1">
          <div class="relative flex-1 min-w-[220px] max-w-sm">
            <Search class="w-4 h-4 text-gray-400 absolute left-3.5 top-1/2 -translate-y-1/2" />
            <input
              v-model="searchQuery"
              type="text"
              :placeholder="$l('Search code, competency, cluster...', 'Cari kode, nama kompetensi, rumpun...')"
              class="w-full pl-9 pr-3 py-2 rounded-xl bg-gray-50 border border-gray-200 text-xs font-medium focus:bg-white focus:border-[#0067AC] focus:outline-none transition"
            />
          </div>

          <select
            v-model="selectedLevelFilter"
            class="px-3 py-2 rounded-xl bg-gray-50 border border-gray-200 text-xs font-semibold text-gray-700 focus:border-[#0067AC] focus:outline-none"
          >
            <option value="ALL">{{ $l('All Levels', 'Semua Level') }}</option>
            <option v-for="lvl in levelOptions" :key="lvl.value" :value="lvl.value">{{ lvl.label }}</option>
          </select>

          <div class="flex items-center bg-gray-100 p-0.5 rounded-xl text-[11px] font-bold">
            <button
              v-for="st in ['ALL', 'ACTIVE', 'INACTIVE']"
              :key="st"
              @click="selectedStatusFilter = st"
              class="px-3 py-1.5 rounded-lg transition cursor-pointer"
              :class="selectedStatusFilter === st ? 'bg-white text-[#0067AC] shadow-2xs' : 'text-gray-600 hover:text-gray-900'"
            >
              {{ st === 'ALL' ? $l('All', 'Semua') : st === 'ACTIVE' ? $l('Active', 'Aktif') : $l('Inactive', 'Tidak Aktif') }}
            </button>
          </div>
        </div>

        <span class="text-xs font-semibold text-gray-500">
          {{ $l(`Showing ${filteredList.length} competencies`, `Menampilkan ${filteredList.length} kompetensi`) }}
        </span>
      </div>

      <div v-if="loading" class="p-10 text-center text-xs text-gray-500">
        {{ $l('Loading master competencies...', 'Memuat data master kompetensi...') }}
      </div>

      <div v-else class="overflow-x-auto">
        <table class="w-full text-left border-collapse text-xs">
          <thead>
            <tr class="bg-[#F8FAFC] text-[11px] font-bold text-gray-600 uppercase tracking-wider border-b border-gray-200">
              <th class="py-3 px-4 w-12 text-center">No</th>
              <th class="py-3 px-4 w-32">{{ $l('Code', 'Kode') }}</th>
              <th class="py-3 px-4 min-w-[240px]">{{ $l('Competency Name', 'Nama Kompetensi') }}</th>
              <th class="py-3 px-4 w-44">{{ $l('Level', 'Level Kemahiran') }}</th>
              <th class="py-3 px-4 w-44">{{ $l('Cluster / Group', 'Rumpun / Bidang') }}</th>
              <th class="py-3 px-4 w-32 text-center">{{ $l('Status', 'Status') }}</th>
              <th class="py-3 px-4 w-32 text-center">{{ $l('Actions', 'Aksi') }}</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-gray-100">
            <tr v-if="filteredList.length === 0">
              <td colspan="7" class="py-10 text-center text-gray-400 font-medium">
                {{ $l('No competency records found.', 'Belum ada data kompetensi yang sesuai.') }}
              </td>
            </tr>
            <tr v-for="(item, idx) in filteredList" :key="item.id" class="hover:bg-blue-50/20 transition">
              <td class="py-3.5 px-4 text-center font-mono text-gray-500">{{ idx + 1 }}</td>
              <td class="py-3.5 px-4 font-mono font-bold text-[#0067AC]">{{ item.code }}</td>
              <td class="py-3.5 px-4">
                <p class="font-bold text-gray-900">{{ item.name }}</p>
                <p v-if="item.description" class="text-[11px] text-gray-500 mt-0.5 line-clamp-2">{{ item.description }}</p>
              </td>
              <td class="py-3.5 px-4">
                <span class="inline-flex items-center px-2.5 py-1 rounded-full text-[11px] font-bold border" :class="levelBadgeClass(item.level)">
                  {{ item.level_label || `Level ${item.level}` }}
                </span>
              </td>
              <td class="py-3.5 px-4 text-gray-700 font-medium">{{ item.cluster || '-' }}</td>
              <td class="py-3.5 px-4 text-center">
                <button
                  type="button"
                  :disabled="togglingId === item.id"
                  @click="handleToggleStatus(item)"
                  class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[11px] font-bold border transition cursor-pointer disabled:opacity-50"
                  :class="item.is_active ? 'bg-emerald-50 text-emerald-700 border-emerald-200 hover:bg-emerald-100' : 'bg-gray-100 text-gray-600 border-gray-200 hover:bg-gray-200'"
                  :title="$l('Click to toggle Active / Inactive', 'Klik untuk ubah status Aktif / Tidak Aktif')"
                >
                  <Power class="w-3 h-3" />
                  <span>{{ item.is_active ? $l('Active', 'Aktif') : $l('Inactive', 'Tidak Aktif') }}</span>
                </button>
              </td>
              <td class="py-3.5 px-4 text-center">
                <div class="inline-flex items-center gap-1">
                  <button
                    @click="openEditModal(item)"
                    class="p-1.5 rounded-lg text-gray-500 hover:text-[#0067AC] hover:bg-blue-50 transition cursor-pointer"
                    :title="$l('Edit Competency', 'Ubah Kompetensi')"
                  >
                    <Edit2 class="w-3.5 h-3.5" />
                  </button>
                  <button
                    @click="confirmDelete(item)"
                    class="p-1.5 rounded-lg text-gray-500 hover:text-rose-600 hover:bg-rose-50 transition cursor-pointer"
                    :title="$l('Delete Competency', 'Hapus Kompetensi')"
                  >
                    <Trash2 class="w-3.5 h-3.5" />
                  </button>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <AuditTrailPanel entity-types="Competency" />

    <!-- Add / Edit Modal -->
    <div v-if="showModal" class="fixed inset-0 z-50 bg-slate-900/45 backdrop-blur-xs flex items-center justify-center p-4">
      <div class="bg-white rounded-3xl max-w-lg w-full shadow-2xl border border-gray-100 overflow-hidden">
        <div class="px-6 py-4 border-b border-gray-100 flex items-center justify-between bg-[#F8FAFC]">
          <div class="flex items-center gap-2.5">
            <Award class="w-4 h-4 text-[#0067AC]" />
            <h3 class="text-sm font-bold text-gray-900">
              {{ editingItem ? $l('Edit Competency', 'Ubah Data Kompetensi') : $l('Add New Competency', 'Tambah Kompetensi Baru') }}
            </h3>
          </div>
          <button @click="showModal = false" class="text-gray-400 hover:text-gray-700 cursor-pointer">
            <X class="w-4 h-4" />
          </button>
        </div>

        <div class="p-6 space-y-4 text-xs">
          <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <div>
              <label class="block font-bold text-gray-700 mb-1.5">{{ $l('Competency Code', 'Kode Kompetensi') }} *</label>
              <input
                v-model="form.code"
                type="text"
                placeholder="KMP-IT-001"
                class="w-full px-3.5 py-2 rounded-xl border border-gray-300 font-mono font-bold text-[#0067AC] focus:border-[#0067AC] focus:outline-none"
              />
            </div>

            <div>
              <label class="block font-bold text-gray-700 mb-1.5">{{ $l('Proficiency Level', 'Level Kompetensi') }} *</label>
              <select
                v-model.number="form.level"
                class="w-full px-3.5 py-2 rounded-xl border border-gray-300 font-semibold text-gray-900 focus:border-[#0067AC] focus:outline-none"
              >
                <option v-for="lvl in levelOptions" :key="lvl.value" :value="lvl.value">{{ lvl.label }}</option>
              </select>
            </div>
          </div>

          <div>
            <label class="block font-bold text-gray-700 mb-1.5">{{ $l('Competency Name', 'Nama Kompetensi') }} *</label>
            <input
              v-model="form.name"
              type="text"
              :placeholder="$l('e.g. Cybersecurity & Data Protection', 'mis. Keamanan Siber & Perlindungan Data')"
              class="w-full px-3.5 py-2 rounded-xl border border-gray-300 font-semibold text-gray-900 focus:border-[#0067AC] focus:outline-none"
            />
          </div>

          <div>
            <label class="block font-bold text-gray-700 mb-1.5">{{ $l('Competency Cluster / Group', 'Rumpun / Bidang Kompetensi') }}</label>
            <input
              v-model="form.cluster"
              list="competency-clusters"
              type="text"
              :placeholder="$l('Select or type cluster', 'Pilih atau ketik rumpun bidang')"
              class="w-full px-3.5 py-2 rounded-xl border border-gray-300 font-medium text-gray-900 focus:border-[#0067AC] focus:outline-none"
            />
            <datalist id="competency-clusters">
              <option v-for="c in clusterSuggestions" :key="c" :value="c" />
            </datalist>
          </div>

          <div>
            <label class="block font-bold text-gray-700 mb-1.5">{{ $l('Description & Behavioral Indicators', 'Deskripsi & Indikator Perilaku') }}</label>
            <textarea
              v-model="form.description"
              rows="3"
              class="w-full px-3.5 py-2 rounded-xl border border-gray-300 text-gray-800 focus:border-[#0067AC] focus:outline-none"
              :placeholder="$l('Competency scope and target capability...', 'Penjelasan ruang lingkup dan standar kemampuan kompetensi...')"
            ></textarea>
          </div>

          <label class="flex items-center gap-2.5 cursor-pointer pt-1">
            <input v-model="form.is_active" type="checkbox" class="rounded border-gray-300 text-[#0067AC] focus:ring-[#0067AC]" />
            <span class="font-bold text-gray-700">{{ $l('Active (available in Program selection)', 'Aktif (dapat dipilih di Program Pelatihan)') }}</span>
          </label>
        </div>

        <div class="px-6 py-4 bg-gray-50 border-t border-gray-100 flex items-center justify-end gap-2.5">
          <button
            type="button"
            @click="showModal = false"
            class="px-4 py-2 rounded-xl border border-gray-300 text-xs font-bold text-gray-600 hover:bg-gray-100 cursor-pointer"
          >
            {{ $l('Cancel', 'Batal') }}
          </button>
          <button
            type="button"
            :disabled="isSubmitting"
            @click="handleSave"
            class="px-5 py-2 rounded-xl bg-[#0067AC] hover:bg-[#00528c] text-white text-xs font-bold flex items-center gap-1.5 shadow-xs disabled:opacity-50 cursor-pointer"
          >
            <Save class="w-3.5 h-3.5" />
            <span>{{ isSubmitting ? $l('Saving...', 'Menyimpan...') : $l('Save Competency', 'Simpan Kompetensi') }}</span>
          </button>
        </div>
      </div>
    </div>

    <!-- Delete Confirmation Modal -->
    <div v-if="showDeleteModal" class="fixed inset-0 z-50 bg-slate-900/45 backdrop-blur-xs flex items-center justify-center p-4">
      <div class="bg-white rounded-3xl max-w-md w-full p-6 shadow-2xl border border-gray-100 space-y-4">
        <div class="flex items-center gap-3">
          <div class="w-10 h-10 rounded-2xl bg-rose-100 text-rose-600 flex items-center justify-center shrink-0">
            <Trash2 class="w-5 h-5" />
          </div>
          <div>
            <h3 class="text-sm font-bold text-gray-900">{{ $l('Delete Competency?', 'Hapus Kompetensi?') }}</h3>
            <p class="text-xs text-gray-500 mt-0.5">{{ itemToDelete?.code }} — {{ itemToDelete?.name }}</p>
          </div>
        </div>
        <div class="flex items-center justify-end gap-2 pt-2">
          <button @click="showDeleteModal = false" class="px-4 py-2 rounded-xl border border-gray-300 text-xs font-bold text-gray-600 hover:bg-gray-100 cursor-pointer">
            {{ $l('Cancel', 'Batal') }}
          </button>
          <button
            :disabled="isDeleting"
            @click="handleDelete"
            class="px-4 py-2 rounded-xl bg-rose-600 hover:bg-rose-700 text-white text-xs font-bold disabled:opacity-50 cursor-pointer"
          >
            {{ isDeleting ? $l('Deleting...', 'Menghapus...') : $l('Delete', 'Hapus') }}
          </button>
        </div>
      </div>
    </div>
  </div>
</template>
