<script setup>
import { ref, computed, onMounted } from 'vue'
import {
  BookOpen,
  Plus,
  Edit2,
  Trash2,
  Search,
  CheckCircle2,
  AlertCircle,
  Users,
  X,
  Save,
  ArrowLeft
} from 'lucide-vue-next'
import apiClient from '@/api/client'
import SubpageHeader from '@/components/SubpageHeader.vue'
import { useI18n } from '@/i18n'
import AuditTrailPanel from '@/components/AuditTrailPanel.vue'
import { useConfirm } from '@/composables/useConfirm'

const { l } = useI18n()
const { confirmAction } = useConfirm()

const emit = defineEmits(['back'])

const loading = ref(true)
const feedbackMsg = ref('')
const feedbackType = ref('success')

const materials = ref([])
const facilitators = ref([])
const stats = ref({
  total: 0,
  active: 0,
  inactive: 0
})

const searchQuery = ref('')
const statusFilter = ref('ALL')

// Modal state
const showModal = ref(false)
const editingItem = ref(null)
const isSubmitting = ref(false)
const facilitatorSearch = ref('')

const form = ref({
  code: '',
  name: '',
  facilitator_ids: [],
  is_active: true
})

// Delete modal
const showDeleteModal = ref(false)
const itemToDelete = ref(null)
const isDeleting = ref(false)

async function fetchData() {
  loading.value = true
  try {
    const [resMat, resFac] = await Promise.all([
      apiClient.get('/training-materials'),
      apiClient.get('/facilitators')
    ])
    materials.value = resMat.data.materials || []
    if (resMat.data.stats) {
      stats.value = resMat.data.stats
    }
    facilitators.value = (resFac.data.facilitators || []).filter(f => f.is_active !== false)
  } catch (err) {
    feedbackType.value = 'error'
    feedbackMsg.value = l(
      'Failed to load material master data.',
      err.response?.data?.message || 'Gagal memuat data master materi.'
    )
  } finally {
    loading.value = false
  }
}

const filteredMaterials = computed(() => {
  return materials.value.filter(m => {
    if (statusFilter.value === 'ACTIVE' && !m.is_active) return false
    if (statusFilter.value === 'INACTIVE' && m.is_active) return false
    if (searchQuery.value.trim()) {
      const q = searchQuery.value.toLowerCase()
      const matchCode = m.code?.toLowerCase().includes(q)
      const matchName = m.name?.toLowerCase().includes(q)
      const matchFac = (m.facilitators || []).some(f => f.name?.toLowerCase().includes(q))
      return matchCode || matchName || matchFac
    }
    return true
  })
})

const filteredFacilitatorsForModal = computed(() => {
  if (!facilitatorSearch.value.trim()) return facilitators.value
  const q = facilitatorSearch.value.toLowerCase()
  return facilitators.value.filter(
    f => f.name?.toLowerCase().includes(q) || f.code?.toLowerCase().includes(q)
  )
})

function openCreateModal() {
  editingItem.value = null
  facilitatorSearch.value = ''
  form.value = {
    code: '',
    name: '',
    facilitator_ids: [],
    is_active: true
  }
  showModal.value = true
}

function openEditModal(item) {
  editingItem.value = item
  facilitatorSearch.value = ''
  form.value = {
    code: item.code || '',
    name: item.name || '',
    facilitator_ids: (item.facilitators || []).map(f => f.id),
    is_active: item.is_active ?? true
  }
  showModal.value = true
}

function toggleFacilitator(id) {
  const idx = form.value.facilitator_ids.indexOf(id)
  if (idx === -1) {
    form.value.facilitator_ids.push(id)
  } else {
    form.value.facilitator_ids.splice(idx, 1)
  }
}

async function handleSave() {
  if (!form.value.name.trim()) {
    feedbackType.value = 'error'
    feedbackMsg.value = l('Material name is required.', 'Nama materi wajib diisi.')
    return
  }

  const ok = await confirmAction({
    title: editingItem.value ? l('Save Material Changes?', 'Simpan Perubahan Materi?') : l('Save New Material?', 'Simpan Materi Baru?'),
    message: l('Are you sure you want to save this material data?', 'Apakah Anda yakin ingin menyimpan data materi ini?'),
    confirmText: l('Yes, Save', 'Ya, Simpan')
  })
  if (!ok) return

  isSubmitting.value = true
  try {
    if (editingItem.value) {
      await apiClient.put(`/training-materials/${editingItem.value.id}`, form.value)
      feedbackType.value = 'success'
      feedbackMsg.value = l('Material master updated successfully.', 'Data master materi berhasil diperbarui.')
    } else {
      await apiClient.post('/training-materials', form.value)
      feedbackType.value = 'success'
      feedbackMsg.value = l('New material added to master data.', 'Materi baru berhasil ditambahkan ke Data Master.')
    }
    showModal.value = false
    await fetchData()
  } catch (err) {
    feedbackType.value = 'error'
    feedbackMsg.value = err.response?.data?.message || l('Failed to save material.', 'Gagal menyimpan data materi.')
  } finally {
    isSubmitting.value = false
  }
}

function confirmDelete(item) {
  itemToDelete.value = item
  showDeleteModal.value = true
}

async function executeDelete() {
  if (!itemToDelete.value) return
  isDeleting.value = true
  try {
    await apiClient.delete(`/training-materials/${itemToDelete.value.id}`)
    feedbackType.value = 'success'
    feedbackMsg.value = l('Material deleted from master data.', 'Data materi berhasil dihapus.')
    showDeleteModal.value = false
    itemToDelete.value = null
    await fetchData()
  } catch (err) {
    feedbackType.value = 'error'
    feedbackMsg.value = err.response?.data?.message || l('Failed to delete material.', 'Gagal menghapus materi.')
  } finally {
    isDeleting.value = false
  }
}

onMounted(() => {
  fetchData()
})
</script>

<template>
  <div class="flex flex-col gap-5">
    <SubpageHeader
      :title="$l('Training Material Master Data', 'Master Data Materi Pelatihan')"
      :subtitle="$l('Manage standard training material codes, titles, and assigned facilitators', 'Kelola kode materi, judul materi pelatihan, serta daftar fasilitator pengampu')"
      :back-label="$l('Back to Classes', 'Kembali ke Daftar Kelas')"
      @back="emit('back')"
    >
      <template #actions>
        <button
          type="button"
          @click="openCreateModal"
          class="px-4 py-2 rounded-full bg-[#0067AC] hover:bg-[#00558F] text-white text-xs font-bold transition flex items-center gap-1.5 shadow-sm cursor-pointer"
        >
          <Plus class="w-4 h-4" />
          <span>{{ $l('Add Material', 'Tambah Materi') }}</span>
        </button>
      </template>
    </SubpageHeader>

    <!-- Feedback Banner -->
    <div
      v-if="feedbackMsg"
      :class="[
        'p-3.5 rounded-2xl flex items-center justify-between gap-3 text-xs font-semibold border',
        feedbackType === 'error' ? 'bg-rose-50 text-rose-800 border-rose-200' : 'bg-emerald-50 text-emerald-800 border-emerald-200'
      ]"
    >
      <div class="flex items-center gap-2">
        <AlertCircle v-if="feedbackType === 'error'" class="w-4 h-4 shrink-0" />
        <CheckCircle2 v-else class="w-4 h-4 shrink-0" />
        <span>{{ feedbackMsg }}</span>
      </div>
      <button type="button" @click="feedbackMsg = ''" class="p-1 hover:opacity-70 cursor-pointer">
        <X class="w-3.5 h-3.5" />
      </button>
    </div>

    <!-- Stats Cards -->
    <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
      <div class="bg-white rounded-3xl p-4 border border-gray-100 shadow-2xs flex items-center gap-3.5">
        <div class="w-11 h-11 rounded-2xl bg-sky-50 text-[#0067AC] flex items-center justify-center shrink-0">
          <BookOpen class="w-5 h-5" />
        </div>
        <div>
          <p class="text-[11px] font-bold text-gray-400 uppercase">{{ $l('Total Materials', 'Total Materi') }}</p>
          <p class="text-xl font-extrabold text-[#002855]">{{ stats.total }}</p>
        </div>
      </div>

      <div class="bg-white rounded-3xl p-4 border border-gray-100 shadow-2xs flex items-center gap-3.5">
        <div class="w-11 h-11 rounded-2xl bg-emerald-50 text-emerald-600 flex items-center justify-center shrink-0">
          <CheckCircle2 class="w-5 h-5" />
        </div>
        <div>
          <p class="text-[11px] font-bold text-gray-400 uppercase">{{ $l('Active Materials', 'Materi Aktif') }}</p>
          <p class="text-xl font-extrabold text-emerald-700">{{ stats.active }}</p>
        </div>
      </div>

      <div class="bg-white rounded-3xl p-4 border border-gray-100 shadow-2xs flex items-center gap-3.5">
        <div class="w-11 h-11 rounded-2xl bg-amber-50 text-amber-600 flex items-center justify-center shrink-0">
          <Users class="w-5 h-5" />
        </div>
        <div>
          <p class="text-[11px] font-bold text-gray-400 uppercase">{{ $l('Registered Facilitators', 'Fasilitator Terdaftar') }}</p>
          <p class="text-xl font-extrabold text-amber-700">{{ facilitators.length }}</p>
        </div>
      </div>
    </div>

    <!-- Search & Filter Bar -->
    <div class="bg-white rounded-3xl p-4 border border-gray-100 shadow-2xs flex flex-col sm:flex-row items-stretch sm:items-center justify-between gap-3">
      <div class="relative flex-1">
        <Search class="w-4 h-4 text-gray-400 absolute left-3.5 top-1/2 -translate-y-1/2" />
        <input
          v-model="searchQuery"
          type="text"
          :placeholder="$l('Search material code, title, or facilitator...', 'Cari kode materi, judul materi, atau fasilitator...')"
          class="w-full pl-10 pr-4 py-2 bg-[#f8fafc] border border-gray-200 rounded-xl text-xs font-medium focus:outline-none focus:border-[#0067AC]"
        />
      </div>

      <div class="flex items-center gap-2">
        <button
          v-for="tab in [
            { id: 'ALL', label: $l('All', 'Semua') },
            { id: 'ACTIVE', label: $l('Active', 'Aktif') },
            { id: 'INACTIVE', label: $l('Inactive', 'Nonaktif') }
          ]"
          :key="tab.id"
          type="button"
          @click="statusFilter = tab.id"
          class="px-3.5 py-2 rounded-xl text-xs font-bold transition cursor-pointer"
          :class="statusFilter === tab.id ? 'bg-[#0067AC] text-white' : 'bg-gray-100 text-gray-600 hover:bg-gray-200'"
        >
          {{ tab.label }}
        </button>
      </div>
    </div>

    <!-- Table -->
    <div class="bg-white rounded-3xl border border-gray-100 shadow-2xs overflow-hidden">
      <div class="overflow-x-auto">
        <table class="w-full text-left border-collapse text-xs">
          <thead>
            <tr class="bg-gray-50 text-[11px] font-extrabold text-gray-500 uppercase tracking-wider border-b border-gray-200">
              <th class="py-3.5 px-4 w-32">{{ $l('Code', 'Kode Materi') }}</th>
              <th class="py-3.5 px-4">{{ $l('Material Title', 'Materi') }}</th>
              <th class="py-3.5 px-4">{{ $l('Facilitators', 'Fasilitator') }}</th>
              <th class="py-3.5 px-4 w-48">{{ $l('Default (Most Frequent)', 'Default (Tersering)') }}</th>
              <th class="py-3.5 px-4 w-28 text-center">{{ $l('Status', 'Status') }}</th>
              <th class="py-3.5 px-4 w-28 text-center">{{ $l('Actions', 'Aksi') }}</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-gray-100">
            <tr v-if="loading">
              <td colspan="6" class="py-10 text-center text-gray-400 font-semibold">
                {{ $l('Loading materials...', 'Memuat data materi...') }}
              </td>
            </tr>
            <tr v-else-if="filteredMaterials.length === 0">
              <td colspan="6" class="py-10 text-center text-gray-400 font-semibold">
                {{ $l('No materials found.', 'Tidak ada data materi.') }}
              </td>
            </tr>
            <tr
              v-for="item in filteredMaterials"
              :key="item.id"
              class="hover:bg-blue-50/20 transition"
            >
              <td class="py-3.5 px-4 font-mono font-bold text-[#0067AC]">
                {{ item.code }}
              </td>
              <td class="py-3.5 px-4 font-bold text-gray-900">
                {{ item.name }}
              </td>
              <td class="py-3.5 px-4">
                <div v-if="item.facilitators?.length" class="flex flex-wrap gap-1.5">
                  <span
                    v-for="fac in item.facilitators"
                    :key="fac.id"
                    class="px-2.5 py-0.5 rounded-full bg-blue-50 text-[#0067AC] border border-blue-200 text-[11px] font-semibold"
                  >
                    {{ fac.name }}
                  </span>
                </div>
                <span v-else class="text-gray-400 italic">{{ $l('None assigned', 'Belum ada fasilitator') }}</span>
              </td>
              <td class="py-3.5 px-4">
                <span
                  v-if="item.default_facilitator"
                  class="px-2.5 py-1 rounded-lg bg-amber-50 text-amber-700 border border-amber-200 text-[11px] font-bold inline-block"
                >
                  {{ item.default_facilitator }}
                </span>
                <span v-else class="text-gray-400">-</span>
              </td>
              <td class="py-3.5 px-4 text-center">
                <span
                  class="px-2.5 py-1 rounded-full text-[10px] font-bold uppercase"
                  :class="item.is_active ? 'bg-emerald-50 text-emerald-700' : 'bg-gray-100 text-gray-500'"
                >
                  {{ item.is_active ? $l('Active', 'Aktif') : $l('Inactive', 'Nonaktif') }}
                </span>
              </td>
              <td class="py-3.5 px-4 text-center">
                <div class="flex items-center justify-center gap-1.5">
                  <button
                    type="button"
                    @click="openEditModal(item)"
                    class="p-1.5 rounded-lg text-gray-500 hover:text-[#0067AC] hover:bg-blue-50 transition cursor-pointer"
                    :title="$l('Edit', 'Ubah')"
                  >
                    <Edit2 class="w-4 h-4" />
                  </button>
                  <button
                    type="button"
                    @click="confirmDelete(item)"
                    class="p-1.5 rounded-lg text-gray-500 hover:text-rose-600 hover:bg-rose-50 transition cursor-pointer"
                    :title="$l('Delete', 'Hapus')"
                  >
                    <Trash2 class="w-4 h-4" />
                  </button>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <AuditTrailPanel entity-types="TrainingMaterial" />

    <!-- Create / Edit Modal -->
    <div v-if="showModal" class="fixed inset-0 z-50 bg-black/40 backdrop-blur-xs flex items-center justify-center p-4">
      <div class="bg-white rounded-3xl shadow-xl border border-gray-100 w-full max-w-lg overflow-hidden">
        <div class="px-6 py-4 border-b border-gray-100 flex items-center justify-between">
          <h3 class="text-sm font-extrabold text-[#002855]">
            {{ editingItem ? $l('Edit Material Master', 'Ubah Master Materi') : $l('Add New Material', 'Tambah Materi Baru') }}
          </h3>
          <button type="button" @click="showModal = false" class="p-1 text-gray-400 hover:text-gray-600 cursor-pointer">
            <X class="w-4 h-4" />
          </button>
        </div>

        <form @submit.prevent="handleSave" class="p-6 space-y-4 text-xs">
          <div>
            <label class="block font-bold text-gray-700 mb-1">
              {{ $l('Material Code', 'Kode Materi') }}
              <span v-if="!editingItem" class="text-gray-400 font-normal">({{ $l('leave blank for auto-code', 'kosongkan untuk otomatis') }})</span>
            </label>
            <input
              v-model="form.code"
              type="text"
              :required="!!editingItem"
              :placeholder="$l('e.g. MAT-001', 'mis. MAT-001')"
              class="w-full px-3.5 py-2 rounded-xl border border-gray-300 font-mono font-bold text-gray-900 focus:border-[#0067AC] focus:outline-none"
            />
          </div>

          <div>
            <label class="block font-bold text-gray-700 mb-1">
              {{ $l('Material Title', 'Nama Materi') }} <span class="text-rose-500">*</span>
            </label>
            <input
              v-model="form.name"
              type="text"
              required
              :placeholder="$l('e.g. Anti-Money Laundering & Governance', 'mis. Anti Pencucian Uang & Tata Kelola')"
              class="w-full px-3.5 py-2 rounded-xl border border-gray-300 font-semibold text-gray-900 focus:border-[#0067AC] focus:outline-none"
            />
          </div>

          <div>
            <div class="flex items-center justify-between mb-1">
              <label class="font-bold text-gray-700">
                {{ $l('Facilitators (Select one or more)', 'Fasilitator (Bisa pilih lebih dari satu)') }}
              </label>
              <span class="text-[11px] font-bold text-[#0067AC]">
                {{ form.facilitator_ids.length }} {{ $l('selected', 'dipilih') }}
              </span>
            </div>

            <input
              v-model="facilitatorSearch"
              type="text"
              :placeholder="$l('Filter facilitators...', 'Cari nama fasilitator...')"
              class="w-full px-3 py-1.5 mb-2 rounded-xl border border-gray-200 bg-[#f8fafc] text-xs focus:border-[#0067AC] focus:outline-none"
            />

            <div class="max-h-44 overflow-y-auto border border-gray-200 rounded-xl divide-y divide-gray-100 bg-[#f8fafc]/50">
              <label
                v-for="fac in filteredFacilitatorsForModal"
                :key="fac.id"
                class="flex items-center gap-2.5 px-3 py-2 hover:bg-blue-50/40 cursor-pointer"
              >
                <input
                  type="checkbox"
                  :checked="form.facilitator_ids.includes(fac.id)"
                  @change="toggleFacilitator(fac.id)"
                  class="w-4 h-4 rounded text-[#0067AC] focus:ring-[#0067AC]"
                />
                <div class="flex-1 min-w-0">
                  <p class="font-bold text-gray-800 truncate">{{ fac.name }}</p>
                  <p class="text-[10px] text-gray-400">{{ fac.code }} &bull; {{ fac.type }}</p>
                </div>
              </label>
              <div v-if="filteredFacilitatorsForModal.length === 0" class="py-4 text-center text-gray-400">
                {{ $l('No facilitators match.', 'Tidak ada fasilitator.') }}
              </div>
            </div>
          </div>

          <label class="flex items-center gap-2 cursor-pointer pt-1">
            <input type="checkbox" v-model="form.is_active" class="w-4 h-4 rounded text-[#0067AC]" />
            <span class="font-bold text-gray-700">{{ $l('Active in class dropdowns', 'Aktif di pilihan materi kelas') }}</span>
          </label>

          <div class="flex justify-end gap-2 pt-3 border-t border-gray-100">
            <button
              type="button"
              @click="showModal = false"
              class="px-4 py-2 rounded-xl border border-gray-200 text-gray-600 font-bold hover:bg-gray-50 cursor-pointer"
            >
              {{ $l('Cancel', 'Batal') }}
            </button>
            <button
              type="submit"
              :disabled="isSubmitting"
              class="px-5 py-2 rounded-xl bg-[#0067AC] hover:bg-[#00558F] text-white font-bold flex items-center gap-1.5 cursor-pointer disabled:opacity-50"
            >
              <Save class="w-3.5 h-3.5" />
              <span>{{ isSubmitting ? $l('Saving...', 'Menyimpan...') : $l('Save', 'Simpan') }}</span>
            </button>
          </div>
        </form>
      </div>
    </div>

    <!-- Delete Confirmation Modal -->
    <div v-if="showDeleteModal" class="fixed inset-0 z-50 bg-black/40 backdrop-blur-xs flex items-center justify-center p-4">
      <div class="bg-white rounded-3xl shadow-xl border border-gray-100 w-full max-w-sm p-6 space-y-4 text-xs">
        <h3 class="text-sm font-extrabold text-gray-900">{{ $l('Delete Material?', 'Hapus Materi?') }}</h3>
        <p class="text-gray-600">
          {{ $l('Are you sure you want to remove', 'Apakah Anda yakin ingin menghapus') }}
          <strong>{{ itemToDelete?.code }} — {{ itemToDelete?.name }}</strong>?
        </p>
        <div class="flex justify-end gap-2 pt-2">
          <button
            type="button"
            @click="showDeleteModal = false"
            class="px-4 py-2 rounded-xl border border-gray-200 text-gray-600 font-bold hover:bg-gray-50 cursor-pointer"
          >
            {{ $l('Cancel', 'Batal') }}
          </button>
          <button
            type="button"
            :disabled="isDeleting"
            @click="executeDelete"
            class="px-4 py-2 rounded-xl bg-rose-600 hover:bg-rose-700 text-white font-bold cursor-pointer disabled:opacity-50"
          >
            {{ isDeleting ? $l('Deleting...', 'Menghapus...') : $l('Delete', 'Hapus') }}
          </button>
        </div>
      </div>
    </div>
  </div>
</template>
