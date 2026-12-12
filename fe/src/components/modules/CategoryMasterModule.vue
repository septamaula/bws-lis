<script setup>
import { ref, computed, onMounted, watch } from 'vue'
import {
  FolderTree,
  FolderPlus,
  Edit2,
  Trash2,
  Search,
  CheckCircle2,
  AlertCircle,
  Building2,
  CreditCard,
  ShieldCheck,
  Terminal,
  Award,
  BookOpen,
  Layers,
  Plus
} from 'lucide-vue-next'
import apiClient from '@/api/client'
import { useI18n } from '@/i18n'
import { useConfirm } from '@/composables/useConfirm'
import AuditTrailPanel from '@/components/AuditTrailPanel.vue'

const props = defineProps({
  initialTab: {
    type: String,
    default: 'categories' // 'categories' | 'main_categories'
  }
})

const emit = defineEmits(['update:tab'])

const { l } = useI18n()
const { confirmAction } = useConfirm()

const activeSubTab = ref(props.initialTab === 'main_categories' ? 'main_categories' : 'categories')
watch(() => props.initialTab, (val) => {
  activeSubTab.value = val === 'main_categories' ? 'main_categories' : 'categories'
})

function switchSubTab(tab) {
  activeSubTab.value = tab
  emit('update:tab', tab)
}

const loading = ref(true)
const feedbackMsg = ref('')
const feedbackType = ref('success')

const categories = ref([])
const mainCategories = ref([])

const searchCategory = ref('')
const filterMainCategoryId = ref('ALL')
const filterStatus = ref('ALL')
const togglingId = ref(null)

// Main Category tab filters
const searchMainCategory = ref('')
const filterMainStatus = ref('ALL')
const togglingMainId = ref(null)

// Category Modal
const showCategoryModal = ref(false)
const editingCategory = ref(null)
const categoryForm = ref({
  code: '',
  main_category_id: '',
  main_category: '',
  name: '',
  description: '',
  icon: 'Building2',
  color: '#0067AC',
  is_active: true
})

// Main Category Modal
const showMainModal = ref(false)
const editingMain = ref(null)
const mainForm = ref({
  code: '',
  name: '',
  description: '',
  is_active: true,
  sort_order: 1
})

// Delete Modal (shared for Category & MainCategory)
const showDeleteModal = ref(false)
const deleteTargetType = ref('category') // 'category' | 'main_category'
const itemToDelete = ref(null)
const isDeleting = ref(false)

const iconOptions = computed(() => [
  { name: 'Building2', label: l('Branch Operations', 'Operasional Cabang') },
  { name: 'CreditCard', label: l('Credit & Financing', 'Kredit & Pembiayaan') },
  { name: 'ShieldCheck', label: l('Risk & Compliance', 'Risiko & Kepatuhan') },
  { name: 'Terminal', label: l('Information Technology', 'Teknologi Informasi') },
  { name: 'Award', label: l('Leadership & Culture', 'Kepemimpinan & Budaya') },
  { name: 'BookOpen', label: l('Academy & Syllabus', 'Akademi & Silabus') }
])

const colorOptions = computed(() => [
  { hex: '#0067AC', label: l('BWS Primary Blue', 'Biru Utama BWS') },
  { hex: '#003876', label: l('BWS Royal Deep', 'Biru Tua BWS') },
  { hex: '#002855', label: l('BWS Navy Dark', 'Biru Dongker BWS') },
  { hex: '#00A0E9', label: l('BWS Cyan Accent', 'Biru Sian BWS') },
  { hex: '#4F46E5', label: l('Banking Indigo', 'Indigo Perbankan') },
  { hex: '#0D9488', label: l('Compliance Teal', 'Toska Kepatuhan') }
])

const colorSelectOptions = computed(() =>
  colorOptions.value.map(c => ({
    value: c.hex,
    label: `● ${c.label}`,
    subLabel: c.hex
  }))
)

const iconSelectOptions = computed(() =>
  iconOptions.value.map(i => ({
    value: i.name,
    label: i.label,
    subLabel: i.name
  }))
)

async function fetchData() {
  loading.value = true
  try {
    const [resCats, resMains] = await Promise.all([
      apiClient.get('/categories'),
      apiClient.get('/main-categories')
    ])
    categories.value = resCats.data.categories || []
    mainCategories.value = resMains.data.main_categories || []
  } catch (err) {
    feedbackType.value = 'error'
    feedbackMsg.value = l('Failed to load training categories.', err.response?.data?.message || 'Gagal memuat kategori pelatihan.')
  } finally {
    loading.value = false
  }
}

onMounted(() => {
  fetchData()
})

const mainCategoryFilterOptions = computed(() => [
  { value: 'ALL', label: l('All Main Categories', 'Semua Main Category') },
  ...mainCategories.value.map(m => ({
    value: String(m.id),
    label: `${m.name}${m.is_active ? '' : ' (' + l('Inactive', 'Non-Aktif') + ')'}`
  }))
])

const activeMainCategorySelectOptions = computed(() => {
  const list = mainCategories.value.filter(m =>
    m.is_active || (editingCategory.value && Number(editingCategory.value.main_category_id) === Number(m.id))
  )
  return [
    { value: '', label: l('-- Select Main Category --', '-- Pilih Main Category --') },
    ...list.map(m => ({
      value: m.id,
      label: `${m.name}${m.is_active ? '' : ' [Non-Aktif]'}`,
      subLabel: `[${m.code}] ${m.description || ''}`
    }))
  ]
})

const filteredCategories = computed(() => {
  return categories.value.filter(c => {
    if (filterMainCategoryId.value !== 'ALL' && String(c.main_category_id || '') !== String(filterMainCategoryId.value)) {
      return false
    }
    if (filterStatus.value === 'ACTIVE' && !c.is_active) return false
    if (filterStatus.value === 'INACTIVE' && c.is_active) return false

    if (!searchCategory.value.trim()) return true
    const q = searchCategory.value.toLowerCase()
    return (
      c.name?.toLowerCase().includes(q) ||
      c.code?.toLowerCase().includes(q) ||
      c.main_category?.toLowerCase().includes(q) ||
      c.main_category_ref?.name?.toLowerCase().includes(q) ||
      c.description?.toLowerCase().includes(q)
    )
  })
})

const filteredMainCategories = computed(() => {
  return mainCategories.value.filter(m => {
    if (filterMainStatus.value === 'ACTIVE' && !m.is_active) return false
    if (filterMainStatus.value === 'INACTIVE' && m.is_active) return false

    if (!searchMainCategory.value.trim()) return true
    const q = searchMainCategory.value.toLowerCase()
    return (
      m.name?.toLowerCase().includes(q) ||
      m.code?.toLowerCase().includes(q) ||
      m.description?.toLowerCase().includes(q)
    )
  })
})

// Category Handlers
function openCreateCategoryModal() {
  editingCategory.value = null
  const firstActiveMain = mainCategories.value.find(m => m.is_active)
  categoryForm.value = {
    code: 'CAT-' + (categories.value.length + 1).toString().padStart(2, '0'),
    main_category_id: firstActiveMain ? firstActiveMain.id : '',
    main_category: firstActiveMain ? firstActiveMain.name : '',
    name: '',
    description: '',
    icon: 'Building2',
    color: '#0067AC',
    is_active: true
  }
  showCategoryModal.value = true
}

function openEditCategoryModal(cat) {
  editingCategory.value = cat
  categoryForm.value = {
    code: cat.code,
    main_category_id: cat.main_category_id || '',
    main_category: cat.main_category || '',
    name: cat.name,
    description: cat.description || '',
    icon: cat.icon || 'Building2',
    color: cat.color || '#0067AC',
    is_active: cat.is_active ?? true
  }
  showCategoryModal.value = true
}

async function submitCategoryForm() {
  const ok = await confirmAction({
    title: editingCategory.value ? l('Update Category?', 'Perbarui Kategori?') : l('Save Category?', 'Simpan Kategori?'),
    message: l('Are you sure you want to save this category?', 'Apakah Anda yakin ingin menyimpan kategori ini?'),
    confirmText: l('Yes, Save', 'Ya, Simpan'),
    variant: 'primary'
  })
  if (!ok) return

  feedbackMsg.value = ''
  try {
    const selectedMain = mainCategories.value.find(m => Number(m.id) === Number(categoryForm.value.main_category_id))
    const payload = {
      ...categoryForm.value,
      main_category_id: categoryForm.value.main_category_id || null,
      main_category: selectedMain ? selectedMain.name : categoryForm.value.main_category
    }

    if (editingCategory.value) {
      await apiClient.put(`/categories/${editingCategory.value.id}`, payload)
      feedbackType.value = 'success'
      feedbackMsg.value = l('Category updated successfully.', 'Kategori berhasil diperbarui.')
    } else {
      await apiClient.post('/categories', payload)
      feedbackType.value = 'success'
      feedbackMsg.value = l('New category created successfully.', 'Kategori baru berhasil dibuat.')
    }
    showCategoryModal.value = false
    await fetchData()
  } catch (err) {
    feedbackType.value = 'error'
    feedbackMsg.value = err.response?.data?.message || l('Failed to save category.', 'Gagal menyimpan kategori.')
  }
}

async function toggleCategoryStatus(cat) {
  togglingId.value = cat.id
  feedbackMsg.value = ''
  try {
    const { data } = await apiClient.patch(`/categories/${cat.id}/toggle-status`)
    const updated = data.category
    if (updated) {
      cat.is_active = updated.is_active
    } else {
      cat.is_active = !cat.is_active
    }
    feedbackType.value = 'success'
    feedbackMsg.value = data.message || l(
      `Category '${cat.name}' is now ${cat.is_active ? 'Active' : 'Inactive'}.`,
      `Status kategori '${cat.name}' diubah menjadi ${cat.is_active ? 'Aktif' : 'Non-Aktif'}.`
    )
  } catch (err) {
    feedbackType.value = 'error'
    feedbackMsg.value = err.response?.data?.message || l('Failed to toggle category status.', 'Gagal mengubah status kategori.')
  } finally {
    togglingId.value = null
  }
}

// Main Category Handlers
function openCreateMainModal() {
  editingMain.value = null
  const nextNum = String(mainCategories.value.length + 1).padStart(2, '0')
  mainForm.value = {
    code: `MAIN-${nextNum}`,
    name: '',
    description: '',
    is_active: true,
    sort_order: mainCategories.value.length + 1
  }
  showMainModal.value = true
}

function openEditMainModal(main) {
  editingMain.value = main
  mainForm.value = {
    code: main.code,
    name: main.name,
    description: main.description || '',
    is_active: main.is_active ?? true,
    sort_order: main.sort_order ?? 1
  }
  showMainModal.value = true
}

async function submitMainForm() {
  const ok = await confirmAction({
    title: editingMain.value ? l('Update Main Category?', 'Perbarui Main Category?') : l('Save Main Category?', 'Simpan Main Category?'),
    message: l('Are you sure you want to save this main category?', 'Apakah Anda yakin ingin menyimpan main category ini?'),
    confirmText: l('Yes, Save', 'Ya, Simpan'),
    variant: 'primary'
  })
  if (!ok) return

  feedbackMsg.value = ''
  try {
    if (editingMain.value) {
      await apiClient.put(`/main-categories/${editingMain.value.id}`, mainForm.value)
      feedbackType.value = 'success'
      feedbackMsg.value = l('Main Category updated successfully.', 'Main Category berhasil diperbarui.')
    } else {
      await apiClient.post('/main-categories', mainForm.value)
      feedbackType.value = 'success'
      feedbackMsg.value = l('New Main Category added successfully.', 'Main Category baru berhasil ditambahkan.')
    }
    showMainModal.value = false
    await fetchData()
  } catch (err) {
    feedbackType.value = 'error'
    feedbackMsg.value = err.response?.data?.message || l('Failed to save Main Category.', 'Gagal menyimpan Main Category.')
  }
}

async function toggleMainStatus(main) {
  togglingMainId.value = main.id
  feedbackMsg.value = ''
  try {
    const { data } = await apiClient.patch(`/main-categories/${main.id}/toggle-status`)
    const updated = data.main_category
    if (updated) {
      main.is_active = updated.is_active
    } else {
      main.is_active = !main.is_active
    }
    feedbackType.value = 'success'
    feedbackMsg.value = data.message || l(
      `Main Category '${main.name}' is now ${main.is_active ? 'Active' : 'Inactive'}.`,
      `Status Main Category '${main.name}' diubah menjadi ${main.is_active ? 'Aktif' : 'Non-Aktif'}.`
    )
    await fetchData()
  } catch (err) {
    feedbackType.value = 'error'
    feedbackMsg.value = err.response?.data?.message || l('Failed to toggle Main Category status.', 'Gagal mengubah status Main Category.')
  } finally {
    togglingMainId.value = null
  }
}

// Delete Handlers
function confirmDelete(item, type = 'category') {
  deleteTargetType.value = type
  itemToDelete.value = item
  showDeleteModal.value = true
}

async function executeDelete() {
  if (!itemToDelete.value) return
  isDeleting.value = true
  feedbackMsg.value = ''
  try {
    const endpoint = deleteTargetType.value === 'main_category'
      ? `/main-categories/${itemToDelete.value.id}`
      : `/categories/${itemToDelete.value.id}`

    const { data } = await apiClient.delete(endpoint)
    feedbackType.value = 'success'
    feedbackMsg.value = data.message || l('Record deleted successfully.', 'Data berhasil dihapus.')
    showDeleteModal.value = false
    itemToDelete.value = null
    await fetchData()
  } catch (err) {
    feedbackType.value = 'error'
    feedbackMsg.value = err.response?.data?.message || l('Failed to delete record.', 'Gagal menghapus data.')
    showDeleteModal.value = false
  } finally {
    isDeleting.value = false
  }
}

function goManageMainCategoriesFromModal() {
  showCategoryModal.value = false
  switchSubTab('main_categories')
}
</script>

<template>
  <div class="space-y-6">

    <!-- Sub-Tab Switcher (Training Categories <-> Master Main Category) -->
    <div class="flex flex-wrap items-center justify-between gap-3">
      <div class="inline-flex items-center p-1 bg-white border border-gray-100 rounded-full shadow-2xs">
        <button
          type="button"
          @click="switchSubTab('categories')"
          class="px-4 py-2 rounded-full text-xs font-bold transition flex items-center gap-2 cursor-pointer"
          :class="activeSubTab === 'categories' ? 'bg-[#0067AC] text-white shadow-xs' : 'text-gray-600 hover:text-gray-900 hover:bg-gray-50'"
        >
          <FolderTree class="w-3.5 h-3.5" />
          <span>{{ l('Training Categories', 'Kategori Pelatihan (TNA)') }}</span>
          <span
            class="px-1.5 py-0.2 rounded-full text-[10px]"
            :class="activeSubTab === 'categories' ? 'bg-white/20 text-white' : 'bg-gray-100 text-gray-600'"
          >
            {{ categories.length }}
          </span>
        </button>

        <button
          type="button"
          @click="switchSubTab('main_categories')"
          class="px-4 py-2 rounded-full text-xs font-bold transition flex items-center gap-2 cursor-pointer"
          :class="activeSubTab === 'main_categories' ? 'bg-[#0067AC] text-white shadow-xs' : 'text-gray-600 hover:text-gray-900 hover:bg-gray-50'"
        >
          <Layers class="w-3.5 h-3.5" />
          <span>{{ l('Main Category Master', 'Master Main Category') }}</span>
          <span
            class="px-1.5 py-0.2 rounded-full text-[10px]"
            :class="activeSubTab === 'main_categories' ? 'bg-white/20 text-white' : 'bg-gray-100 text-gray-600'"
          >
            {{ mainCategories.length }}
          </span>
        </button>
      </div>
    </div>

    <!-- Feedback Banner -->
    <div v-if="feedbackMsg" class="transition-all">
      <div
        class="px-4 py-3 rounded-2xl text-xs flex items-center justify-between shadow-2xs border"
        :class="feedbackType === 'success' ? 'bg-[#EBF4FC] text-[#0067AC] border-blue-200' : 'bg-rose-50 text-rose-700 border-rose-200'"
      >
        <div class="flex items-center gap-2">
          <CheckCircle2 v-if="feedbackType === 'success'" class="w-4 h-4 shrink-0 text-[#0067AC]" />
          <AlertCircle v-else class="w-4 h-4 shrink-0 text-rose-600" />
          <span>{{ feedbackMsg }}</span>
        </div>
        <button @click="feedbackMsg = ''" class="font-bold text-sm hover:opacity-75">&times;</button>
      </div>
    </div>

    <!-- =================================================================== -->
    <!-- TAB 1: TRAINING CATEGORIES LIST                                     -->
    <!-- =================================================================== -->
    <template v-if="activeSubTab === 'categories'">
      <!-- Top Metric Counters -->
      <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
        <div class="bg-white rounded-2xl p-4 shadow-sm border border-gray-100 flex items-center gap-3">
          <div class="w-10 h-10 rounded-xl bg-blue-50 text-[#0067AC] flex items-center justify-center font-bold">
            <FolderTree class="w-5 h-5" />
          </div>
          <div>
            <p class="text-[11px] text-gray-400 font-medium">{{ l('Total Categories', 'Total Kategori') }}</p>
            <p class="text-xl font-extrabold text-gray-900">{{ categories.length }} {{ l('Categories', 'Kategori') }}</p>
          </div>
        </div>

        <div class="bg-white rounded-2xl p-4 shadow-sm border border-gray-100 flex items-center gap-3">
          <div class="w-10 h-10 rounded-xl bg-emerald-50 text-emerald-700 flex items-center justify-center font-bold">
            <CheckCircle2 class="w-5 h-5" />
          </div>
          <div>
            <p class="text-[11px] text-gray-400 font-medium">{{ l('Active Categories', 'Kategori Aktif') }}</p>
            <p class="text-xl font-extrabold text-gray-900">{{ categories.filter(c => c.is_active).length }} {{ l('Active', 'Aktif') }}</p>
          </div>
        </div>

        <div class="bg-white rounded-2xl p-4 shadow-sm border border-gray-100 flex items-center gap-3">
          <div class="w-10 h-10 rounded-xl bg-purple-50 text-purple-700 flex items-center justify-center font-bold">
            <Layers class="w-5 h-5" />
          </div>
          <div>
            <p class="text-[11px] text-gray-400 font-medium">{{ l('Master Main Categories', 'Master Main Category') }}</p>
            <p class="text-xl font-extrabold text-gray-900">{{ mainCategories.filter(m => m.is_active).length }} / {{ mainCategories.length }} {{ l('Active', 'Aktif') }}</p>
          </div>
        </div>
      </div>

      <!-- Main Card Container: Categories List -->
      <div class="bg-white rounded-3xl p-6 shadow-sm border border-gray-100 space-y-5">
        <div class="flex flex-col lg:flex-row items-stretch lg:items-center justify-between gap-3 border-b border-gray-100 pb-4">
          <div class="flex flex-wrap items-center gap-2.5 flex-1">
            <div class="relative flex-1 min-w-[200px] max-w-xs">
              <Search class="w-4 h-4 text-gray-400 absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none" />
              <input
                v-model="searchCategory"
                type="text"
                :placeholder="l('Search category, main category, or code...', 'Cari nama, main category, atau kode...')"
                class="w-full bg-[#F8FAFC] focus:bg-white text-xs text-gray-800 rounded-full pl-9 pr-4 py-2 border border-gray-200 focus:border-[#0067AC] focus:outline-none transition"
              />
            </div>

            <select
              v-model="filterMainCategoryId"
              class="bg-[#F8FAFC] text-xs font-semibold text-gray-700 rounded-full px-3.5 py-2 border border-gray-200 focus:border-[#0067AC] focus:outline-none cursor-pointer"
            >
              <option v-for="opt in mainCategoryFilterOptions" :key="opt.value" :value="opt.value">
                {{ opt.label }}
              </option>
            </select>

            <div class="inline-flex items-center p-0.5 rounded-full bg-[#F8FAFC] border border-gray-200 text-[11px] font-bold">
              <button
                type="button"
                @click="filterStatus = 'ALL'"
                class="px-3 py-1 rounded-full transition cursor-pointer"
                :class="filterStatus === 'ALL' ? 'bg-[#0067AC] text-white' : 'text-gray-600 hover:text-gray-900'"
              >
                {{ l('All', 'Semua') }}
              </button>
              <button
                type="button"
                @click="filterStatus = 'ACTIVE'"
                class="px-3 py-1 rounded-full transition cursor-pointer"
                :class="filterStatus === 'ACTIVE' ? 'bg-emerald-600 text-white' : 'text-gray-600 hover:text-gray-900'"
              >
                {{ l('Active', 'Aktif') }}
              </button>
              <button
                type="button"
                @click="filterStatus = 'INACTIVE'"
                class="px-3 py-1 rounded-full transition cursor-pointer"
                :class="filterStatus === 'INACTIVE' ? 'bg-gray-700 text-white' : 'text-gray-600 hover:text-gray-900'"
              >
                {{ l('Inactive', 'Non-Aktif') }}
              </button>
            </div>
          </div>

          <div class="flex items-center justify-between lg:justify-end gap-2.5 shrink-0">
            <button
              type="button"
              @click="switchSubTab('main_categories')"
              class="px-3.5 py-2 rounded-full border border-blue-200 bg-blue-50/70 hover:bg-blue-100 text-[#0067AC] text-xs font-bold flex items-center gap-1.5 transition cursor-pointer"
            >
              <Layers class="w-3.5 h-3.5" />
              <span>{{ l('Manage Main Category', 'Kelola Main Category') }}</span>
            </button>
            <AppButton
              variant="primary"
              pill
              icon="folder-plus"
              @click="openCreateCategoryModal"
            >
              {{ l('Add Category', 'Tambah Kategori') }}
            </AppButton>
          </div>
        </div>

        <!-- Categories Table -->
        <div class="overflow-x-auto rounded-2xl border border-gray-100">
          <table class="w-full text-left border-collapse text-xs">
            <thead>
              <tr class="bg-[#F8FAFC] border-b border-gray-200 text-gray-500 font-bold uppercase tracking-wider text-[10px]">
                <th class="py-3 px-4 w-12 text-center">No</th>
                <th class="py-3 px-4 w-28">{{ l('Code', 'Kode') }}</th>
                <th class="py-3 px-4 w-44">{{ l('Main Category', 'Main Category') }}</th>
                <th class="py-3 px-4">{{ l('Training Category Name', 'Nama Kategori Pelatihan') }}</th>
                <th class="py-3 px-4">{{ l('Competency Target Description', 'Deskripsi Sasaran Kompetensi') }}</th>
                <th class="py-3 px-4 text-center w-36">{{ l('Status (TNA)', 'Status (TNA)') }}</th>
                <th class="py-3 px-4 text-center w-24">{{ l('Actions', 'Aksi') }}</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
              <tr
                v-for="(cat, idx) in filteredCategories"
                :key="cat.id"
                class="hover:bg-blue-50/30 transition group"
                :class="{ 'opacity-65 bg-gray-50/50': !cat.is_active }"
              >
                <td class="py-3.5 px-4 text-center text-gray-400 font-semibold">{{ idx + 1 }}</td>
                <td class="py-3.5 px-4 font-mono font-bold text-[#0067AC]">
                  {{ cat.code }}
                </td>
                <td class="py-3.5 px-4">
                  <div v-if="cat.main_category_ref?.name || cat.main_category" class="flex items-center gap-1.5 flex-wrap">
                    <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-[10px] font-extrabold bg-[#EBF4FC] text-[#0067AC] border border-blue-200">
                      {{ cat.main_category_ref?.name || cat.main_category }}
                    </span>
                    <span
                      v-if="cat.main_category_ref && !cat.main_category_ref.is_active"
                      class="inline-flex items-center px-1.5 py-0.5 rounded text-[9px] font-bold bg-amber-100 text-amber-800"
                    >
                      {{ l('Main Inactive', 'Induk Non-Aktif') }}
                    </span>
                  </div>
                  <span v-else class="text-gray-400 italic text-[11px]">-</span>
                </td>
                <td class="py-3.5 px-4 font-bold text-gray-900">
                  <div class="flex items-center gap-2.5">
                    <div
                      class="w-7 h-7 rounded-lg flex items-center justify-center text-white shrink-0 shadow-2xs"
                      :style="{ backgroundColor: cat.color || '#0067AC' }"
                    >
                      <Building2 v-if="cat.icon === 'Building2'" class="w-3.5 h-3.5" />
                      <CreditCard v-else-if="cat.icon === 'CreditCard'" class="w-3.5 h-3.5" />
                      <ShieldCheck v-else-if="cat.icon === 'ShieldCheck'" class="w-3.5 h-3.5" />
                      <Terminal v-else-if="cat.icon === 'Terminal'" class="w-3.5 h-3.5" />
                      <Award v-else-if="cat.icon === 'Award'" class="w-3.5 h-3.5" />
                      <BookOpen v-else class="w-3.5 h-3.5" />
                    </div>
                    <span>{{ cat.name }}</span>
                  </div>
                </td>
                <td class="py-3.5 px-4 text-gray-600 leading-relaxed max-w-md">
                  {{ cat.description || '-' }}
                </td>
                <td class="py-3.5 px-4 text-center">
                  <button
                    type="button"
                    :disabled="togglingId === cat.id"
                    @click="toggleCategoryStatus(cat)"
                    class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[10px] font-extrabold uppercase transition cursor-pointer disabled:opacity-50"
                    :class="cat.is_active
                      ? 'bg-emerald-50 text-emerald-700 border border-emerald-200 hover:bg-emerald-100'
                      : 'bg-gray-100 text-gray-600 border border-gray-300 hover:bg-gray-200'"
                    :title="cat.is_active
                      ? l('Click to deactivate (will not appear in TNA)', 'Klik untuk menonaktifkan (tidak dapat dipanggil di TNA)')
                      : l('Click to activate (will appear in TNA)', 'Klik untuk mengaktifkan agar dapat dipanggil di TNA')"
                  >
                    <span class="w-1.5 h-1.5 rounded-full" :class="cat.is_active ? 'bg-emerald-500' : 'bg-gray-400'"></span>
                    <span>{{ cat.is_active ? l('ACTIVE', 'AKTIF') : l('INACTIVE', 'NON-AKTIF') }}</span>
                  </button>
                </td>
                <td class="py-3.5 px-4 text-center">
                  <div class="flex items-center justify-center gap-1.5">
                    <button
                      @click="openEditCategoryModal(cat)"
                      class="p-1.5 rounded-lg text-[#0067AC] hover:bg-blue-50 transition cursor-pointer"
                      :title="l('Edit Category', 'Ubah Kategori')"
                    >
                      <Edit2 class="w-3.5 h-3.5" />
                    </button>
                    <button
                      @click="confirmDelete(cat, 'category')"
                      class="p-1.5 rounded-lg text-rose-600 hover:bg-rose-50 transition cursor-pointer"
                      :title="l('Delete Category', 'Hapus Kategori')"
                    >
                      <Trash2 class="w-3.5 h-3.5" />
                    </button>
                  </div>
                </td>
              </tr>

              <tr v-if="filteredCategories.length === 0">
                <td colspan="7" class="py-8 text-center text-gray-400 italic">
                  {{ loading ? l('Loading category data...', 'Memuat data kategori...') : l('No categories found.', 'Tidak ada kategori ditemukan.') }}
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </template>

    <!-- =================================================================== -->
    <!-- TAB 2: MASTER MAIN CATEGORY CRUD                                    -->
    <!-- =================================================================== -->
    <template v-else>
      <!-- Top Metric Counters -->
      <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
        <div class="bg-white rounded-2xl p-4 shadow-sm border border-gray-100 flex items-center gap-3">
          <div class="w-10 h-10 rounded-xl bg-blue-50 text-[#0067AC] flex items-center justify-center font-bold">
            <Layers class="w-5 h-5" />
          </div>
          <div>
            <p class="text-[11px] text-gray-400 font-medium">{{ l('Total Main Categories', 'Total Main Category') }}</p>
            <p class="text-xl font-extrabold text-gray-900">{{ mainCategories.length }} {{ l('Groups', 'Kelompok') }}</p>
          </div>
        </div>

        <div class="bg-white rounded-2xl p-4 shadow-sm border border-gray-100 flex items-center gap-3">
          <div class="w-10 h-10 rounded-xl bg-emerald-50 text-emerald-700 flex items-center justify-center font-bold">
            <CheckCircle2 class="w-5 h-5" />
          </div>
          <div>
            <p class="text-[11px] text-gray-400 font-medium">{{ l('Active Main Categories', 'Main Category Aktif') }}</p>
            <p class="text-xl font-extrabold text-gray-900">{{ mainCategories.filter(m => m.is_active).length }} {{ l('Active', 'Aktif') }}</p>
          </div>
        </div>

        <div class="bg-white rounded-2xl p-4 shadow-sm border border-gray-100 flex items-center gap-3">
          <div class="w-10 h-10 rounded-xl bg-indigo-50 text-indigo-700 flex items-center justify-center font-bold">
            <FolderTree class="w-5 h-5" />
          </div>
          <div>
            <p class="text-[11px] text-gray-400 font-medium">{{ l('Mapped Training Categories', 'Kategori Terhubung') }}</p>
            <p class="text-xl font-extrabold text-gray-900">{{ categories.filter(c => c.main_category_id).length }} {{ l('Categories', 'Kategori') }}</p>
          </div>
        </div>
      </div>

      <div class="bg-white rounded-3xl p-6 shadow-sm border border-gray-100 space-y-5">
        <div class="flex flex-col lg:flex-row items-stretch lg:items-center justify-between gap-3 border-b border-gray-100 pb-4">
          <div class="flex flex-wrap items-center gap-2.5 flex-1">
            <div class="relative flex-1 min-w-[200px] max-w-xs">
              <Search class="w-4 h-4 text-gray-400 absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none" />
              <input
                v-model="searchMainCategory"
                type="text"
                :placeholder="l('Search main category name or code...', 'Cari nama atau kode main category...')"
                class="w-full bg-[#F8FAFC] focus:bg-white text-xs text-gray-800 rounded-full pl-9 pr-4 py-2 border border-gray-200 focus:border-[#0067AC] focus:outline-none transition"
              />
            </div>

            <div class="inline-flex items-center p-0.5 rounded-full bg-[#F8FAFC] border border-gray-200 text-[11px] font-bold">
              <button
                type="button"
                @click="filterMainStatus = 'ALL'"
                class="px-3 py-1 rounded-full transition cursor-pointer"
                :class="filterMainStatus === 'ALL' ? 'bg-[#0067AC] text-white' : 'text-gray-600 hover:text-gray-900'"
              >
                {{ l('All', 'Semua') }}
              </button>
              <button
                type="button"
                @click="filterMainStatus = 'ACTIVE'"
                class="px-3 py-1 rounded-full transition cursor-pointer"
                :class="filterMainStatus === 'ACTIVE' ? 'bg-emerald-600 text-white' : 'text-gray-600 hover:text-gray-900'"
              >
                {{ l('Active', 'Aktif') }}
              </button>
              <button
                type="button"
                @click="filterMainStatus = 'INACTIVE'"
                class="px-3 py-1 rounded-full transition cursor-pointer"
                :class="filterMainStatus === 'INACTIVE' ? 'bg-gray-700 text-white' : 'text-gray-600 hover:text-gray-900'"
              >
                {{ l('Inactive', 'Non-Aktif') }}
              </button>
            </div>
          </div>

          <div class="flex items-center justify-end gap-2.5 shrink-0">
            <button
              type="button"
              @click="openCreateMainModal"
              class="px-4 py-2 rounded-full bg-[#0067AC] hover:bg-[#00528c] text-white text-xs font-bold flex items-center gap-1.5 shadow-xs transition cursor-pointer"
            >
              <Plus class="w-3.5 h-3.5" />
              <span>{{ l('Add Main Category', 'Tambah Main Category') }}</span>
            </button>
          </div>
        </div>

        <div class="overflow-x-auto rounded-2xl border border-gray-100">
          <table class="w-full text-left border-collapse text-xs">
            <thead>
              <tr class="bg-[#F8FAFC] border-b border-gray-200 text-gray-500 font-bold uppercase tracking-wider text-[10px]">
                <th class="py-3 px-4 w-12 text-center">No</th>
                <th class="py-3 px-4 w-32">{{ l('Code', 'Kode') }}</th>
                <th class="py-3 px-4 w-56">{{ l('Main Category Name', 'Nama Main Category') }}</th>
                <th class="py-3 px-4">{{ l('Description', 'Deskripsi') }}</th>
                <th class="py-3 px-4 text-center w-36">{{ l('Linked Categories', 'Jml Kategori') }}</th>
                <th class="py-3 px-4 text-center w-36">{{ l('Status (TNA)', 'Status (TNA)') }}</th>
                <th class="py-3 px-4 text-center w-24">{{ l('Actions', 'Aksi') }}</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
              <tr
                v-for="(m, idx) in filteredMainCategories"
                :key="m.id"
                class="hover:bg-blue-50/30 transition"
                :class="{ 'opacity-65 bg-gray-50/50': !m.is_active }"
              >
                <td class="py-3.5 px-4 text-center text-gray-400 font-semibold">{{ idx + 1 }}</td>
                <td class="py-3.5 px-4 font-mono font-bold text-[#0067AC]">{{ m.code }}</td>
                <td class="py-3.5 px-4">
                  <span class="inline-flex items-center px-3 py-1 rounded-full text-xs font-extrabold bg-[#EBF4FC] text-[#0067AC] border border-blue-200">
                    {{ m.name }}
                  </span>
                </td>
                <td class="py-3.5 px-4 text-gray-600 leading-relaxed">{{ m.description || '-' }}</td>
                <td class="py-3.5 px-4 text-center">
                  <span class="font-mono font-bold text-gray-800 bg-gray-100 px-2.5 py-0.5 rounded-full text-[11px]">
                    {{ m.categories_count ?? 0 }} {{ l('Categories', 'Kategori') }}
                  </span>
                </td>
                <td class="py-3.5 px-4 text-center">
                  <button
                    type="button"
                    :disabled="togglingMainId === m.id"
                    @click="toggleMainStatus(m)"
                    class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[10px] font-extrabold uppercase transition cursor-pointer disabled:opacity-50"
                    :class="m.is_active
                      ? 'bg-emerald-50 text-emerald-700 border border-emerald-200 hover:bg-emerald-100'
                      : 'bg-gray-100 text-gray-600 border border-gray-300 hover:bg-gray-200'"
                    :title="m.is_active
                      ? l('Click to deactivate Main Category', 'Klik untuk menonaktifkan Main Category (kategori turunannya tidak dapat dipilih di TNA)')
                      : l('Click to activate Main Category', 'Klik untuk mengaktifkan Main Category')"
                  >
                    <span class="w-1.5 h-1.5 rounded-full" :class="m.is_active ? 'bg-emerald-500' : 'bg-gray-400'"></span>
                    <span>{{ m.is_active ? l('ACTIVE', 'AKTIF') : l('INACTIVE', 'NON-AKTIF') }}</span>
                  </button>
                </td>
                <td class="py-3.5 px-4 text-center">
                  <div class="flex items-center justify-center gap-1.5">
                    <button
                      @click="openEditMainModal(m)"
                      class="p-1.5 rounded-lg text-[#0067AC] hover:bg-blue-50 transition cursor-pointer"
                      :title="l('Edit Main Category', 'Ubah Main Category')"
                    >
                      <Edit2 class="w-3.5 h-3.5" />
                    </button>
                    <button
                      @click="confirmDelete(m, 'main_category')"
                      class="p-1.5 rounded-lg text-rose-600 hover:bg-rose-50 transition cursor-pointer"
                      :title="l('Delete Main Category', 'Hapus Main Category')"
                    >
                      <Trash2 class="w-3.5 h-3.5" />
                    </button>
                  </div>
                </td>
              </tr>

              <tr v-if="filteredMainCategories.length === 0">
                <td colspan="7" class="py-8 text-center text-gray-400 italic">
                  {{ loading ? l('Loading main category data...', 'Memuat data main category...') : l('No main categories found.', 'Tidak ada main category ditemukan.') }}
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </template>

    <!-- MODAL: TAMBAH / EDIT KATEGORI -->
    <div v-if="showCategoryModal" class="fixed inset-0 bg-slate-900/50 backdrop-blur-xs flex items-center justify-center p-4 z-50">
      <div class="bg-white rounded-3xl p-6 sm:p-7 max-w-lg w-full shadow-2xl border border-gray-100 space-y-5 animate-scaleIn">
        <div class="flex items-center justify-between border-b border-gray-100 pb-3">
          <div class="flex items-center gap-2">
            <div class="w-8 h-8 rounded-xl bg-[#EBF4FC] text-[#0067AC] flex items-center justify-center font-bold">
              <FolderTree class="w-4 h-4" />
            </div>
            <div>
              <h3 class="font-bold text-sm text-gray-900">
                {{ editingCategory ? l('Edit Training Category', 'Ubah Kategori Pelatihan') : l('Add New Category', 'Tambah Kategori Baru') }}
              </h3>
              <p class="text-[11px] text-gray-400">{{ l('Core training competency tracks at Bank Woori Saudara', 'Rumpun keahlian utama diklat Bank Woori Saudara') }}</p>
            </div>
          </div>
          <button @click="showCategoryModal = false" class="text-gray-400 hover:text-gray-600 font-bold text-lg">&times;</button>
        </div>

        <form @submit.prevent="submitCategoryForm" class="space-y-4 text-xs">
          <div class="grid grid-cols-2 gap-3">
            <div class="space-y-1">
              <label class="block font-bold text-gray-700">{{ l('Category Code *', 'Kode Kategori *') }}</label>
              <input
                v-model="categoryForm.code"
                type="text"
                required
                placeholder="CAT-OPS"
                class="w-full bg-[#F8FAFC] rounded-xl px-3 py-2 border border-gray-200 focus:border-[#0067AC] focus:bg-white focus:outline-none font-mono uppercase"
              />
            </div>

            <div class="space-y-1">
              <label class="block font-bold text-gray-700">{{ l('Corporate Accent Color *', 'Warna Aksen Korporat *') }}</label>
              <AppSearchableSelect
                v-model="categoryForm.color"
                :options="colorSelectOptions"
                :placeholder="l('Select accent color...', 'Pilih warna aksen...')"
                :search-placeholder="l('Search color...', 'Cari warna...')"
                input-class="bg-[#F8FAFC] rounded-xl px-3 py-2 border-gray-200 font-bold"
              />
            </div>
          </div>

          <div class="space-y-1.5">
            <div class="flex items-center justify-between">
              <label class="block font-bold text-gray-700">{{ l('Main Category', 'Main Category (Dari Master Main Category)') }}</label>
              <button
                type="button"
                @click="goManageMainCategoriesFromModal"
                class="text-[10px] font-bold text-[#0067AC] hover:underline cursor-pointer"
              >
                + {{ l('Manage Main Category', 'Kelola Master Main Category') }}
              </button>
            </div>
            <AppSearchableSelect
              v-model="categoryForm.main_category_id"
              :options="activeMainCategorySelectOptions"
              :placeholder="l('-- Select Main Category --', '-- Pilih Main Category --')"
              :search-placeholder="l('Search main category...', 'Cari main category...')"
              input-class="bg-[#F8FAFC] rounded-xl px-3 py-2 border-gray-200 font-semibold"
            />
          </div>

          <div class="space-y-1">
            <label class="block font-bold text-gray-700">{{ l('Training Category Name *', 'Nama Kategori Pelatihan *') }}</label>
            <input
              v-model="categoryForm.name"
              type="text"
              required
              :placeholder="l('e.g. Banking Operations & Service', 'Contoh: Operasional & Layanan Perbankan')"
              class="w-full bg-[#F8FAFC] rounded-xl px-3 py-2 border border-gray-200 focus:border-[#0067AC] focus:bg-white focus:outline-none font-medium"
            />
          </div>

          <div class="space-y-1">
            <label class="block font-bold text-gray-700">{{ l('Category Icon *', 'Ikon Kategori *') }}</label>
            <AppSearchableSelect
              v-model="categoryForm.icon"
              :options="iconSelectOptions"
              :placeholder="l('Select category icon...', 'Pilih ikon kategori...')"
              :search-placeholder="l('Search icon...', 'Cari ikon...')"
              input-class="bg-[#F8FAFC] rounded-xl px-3 py-2 border-gray-200"
            />
          </div>

          <div class="space-y-1">
            <label class="block font-bold text-gray-700">{{ l('Competency Target Description', 'Deskripsi Sasaran Kompetensi') }}</label>
            <textarea
              v-model="categoryForm.description"
              rows="3"
              :placeholder="l('Describe the curriculum scope and target competencies for this category...', 'Jelaskan cakupan materi dan kompetensi dalam kategori ini...')"
              class="w-full bg-[#F8FAFC] rounded-xl p-3 border border-gray-200 focus:border-[#0067AC] focus:bg-white focus:outline-none leading-relaxed"
            ></textarea>
          </div>

          <div class="flex items-center gap-2 pt-1">
            <input
              type="checkbox"
              id="catActive"
              v-model="categoryForm.is_active"
              class="rounded text-[#0067AC] focus:ring-[#0067AC]"
            />
            <label for="catActive" class="font-bold text-gray-700 cursor-pointer">{{ l('Active Category Status for TNA Proposals', 'Status Kategori Aktif untuk Usulan TNA') }}</label>
          </div>

          <div class="flex items-center justify-end gap-2 pt-3 border-t border-gray-100">
            <button
              type="button"
              @click="showCategoryModal = false"
              class="px-4 py-2 rounded-xl text-gray-600 hover:bg-gray-100 font-bold transition"
            >
              {{ l('Cancel', 'Batal') }}
            </button>
            <button
              type="submit"
              class="px-5 py-2 rounded-xl bg-[#0067AC] hover:bg-[#00528c] text-white font-bold transition shadow-xs"
            >
              {{ l('Save Category', 'Simpan Kategori') }}
            </button>
          </div>
        </form>
      </div>
    </div>

    <!-- MODAL: TAMBAH / EDIT MAIN CATEGORY -->
    <div v-if="showMainModal" class="fixed inset-0 bg-slate-900/50 backdrop-blur-xs flex items-center justify-center p-4 z-50">
      <div class="bg-white rounded-3xl p-6 sm:p-7 max-w-md w-full shadow-2xl border border-gray-100 space-y-5 animate-scaleIn">
        <div class="flex items-center justify-between border-b border-gray-100 pb-3">
          <div class="flex items-center gap-2">
            <div class="w-8 h-8 rounded-xl bg-[#EBF4FC] text-[#0067AC] flex items-center justify-center font-bold">
              <Layers class="w-4 h-4" />
            </div>
            <div>
              <h3 class="font-bold text-sm text-gray-900">
                {{ editingMain ? l('Edit Main Category', 'Ubah Main Category') : l('Add Main Category', 'Tambah Main Category') }}
              </h3>
              <p class="text-[11px] text-gray-400">{{ l('Top-level competency grouping (e.g. IT, Operasional, Kredit)', 'Pengelompokan induk utama kategori pelatihan') }}</p>
            </div>
          </div>
          <button @click="showMainModal = false" class="text-gray-400 hover:text-gray-600 font-bold text-lg">&times;</button>
        </div>

        <form @submit.prevent="submitMainForm" class="space-y-4 text-xs">
          <div class="grid grid-cols-2 gap-3">
            <div class="space-y-1">
              <label class="block font-bold text-gray-700">{{ l('Code *', 'Kode *') }}</label>
              <input
                v-model="mainForm.code"
                type="text"
                required
                placeholder="MAIN-IT"
                class="w-full bg-[#F8FAFC] rounded-xl px-3 py-2 border border-gray-200 focus:border-[#0067AC] focus:bg-white focus:outline-none font-mono uppercase"
              />
            </div>

            <div class="space-y-1">
              <label class="block font-bold text-gray-700">{{ l('Sort Order', 'Urutan') }}</label>
              <input
                v-model.number="mainForm.sort_order"
                type="number"
                min="1"
                class="w-full bg-[#F8FAFC] rounded-xl px-3 py-2 border border-gray-200 focus:border-[#0067AC] focus:bg-white focus:outline-none font-mono"
              />
            </div>
          </div>

          <div class="space-y-1">
            <label class="block font-bold text-gray-700">{{ l('Main Category Name *', 'Nama Main Category *') }}</label>
            <input
              v-model="mainForm.name"
              type="text"
              required
              :placeholder="l('e.g. IT', 'Contoh: IT')"
              class="w-full bg-[#F8FAFC] rounded-xl px-3 py-2 border border-gray-200 focus:border-[#0067AC] focus:bg-white focus:outline-none font-bold"
            />
          </div>

          <div class="space-y-1">
            <label class="block font-bold text-gray-700">{{ l('Description', 'Deskripsi') }}</label>
            <textarea
              v-model="mainForm.description"
              rows="2"
              :placeholder="l('Scope or notes for this Main Category...', 'Keterangan cakupan Main Category...')"
              class="w-full bg-[#F8FAFC] rounded-xl p-3 border border-gray-200 focus:border-[#0067AC] focus:bg-white focus:outline-none"
            ></textarea>
          </div>

          <div class="flex items-center gap-2 pt-1">
            <input
              type="checkbox"
              id="mainActive"
              v-model="mainForm.is_active"
              class="rounded text-[#0067AC] focus:ring-[#0067AC]"
            />
            <label for="mainActive" class="font-bold text-gray-700 cursor-pointer">{{ l('Active Status (Allow selection in TNA)', 'Status Aktif (Dapat digunakan di TNA)') }}</label>
          </div>

          <div class="flex items-center justify-end gap-2 pt-3 border-t border-gray-100">
            <button
              type="button"
              @click="showMainModal = false"
              class="px-4 py-2 rounded-xl text-gray-600 hover:bg-gray-100 font-bold transition"
            >
              {{ l('Cancel', 'Batal') }}
            </button>
            <button
              type="submit"
              class="px-5 py-2 rounded-xl bg-[#0067AC] hover:bg-[#00528c] text-white font-bold transition shadow-xs"
            >
              {{ l('Save Main Category', 'Simpan Main Category') }}
            </button>
          </div>
        </form>
      </div>
    </div>

    <!-- MODAL: KONFIRMASI HAPUS -->
    <div v-if="showDeleteModal" class="fixed inset-0 bg-slate-900/50 backdrop-blur-xs flex items-center justify-center p-4 z-50">
      <div class="bg-white rounded-3xl p-6 max-w-sm w-full shadow-2xl border border-gray-100 space-y-4 animate-scaleIn text-center">
        <div class="w-12 h-12 rounded-2xl bg-rose-50 text-rose-600 flex items-center justify-center mx-auto">
          <Trash2 class="w-6 h-6" />
        </div>
        <div>
          <h3 class="font-bold text-base text-gray-900">
            {{ deleteTargetType === 'main_category' ? l('Delete Main Category?', 'Hapus Main Category?') : l('Delete Training Category?', 'Hapus Kategori Pelatihan?') }}
          </h3>
          <p class="text-xs text-gray-500 mt-1">
            {{ l('Are you sure you want to delete', 'Apakah Anda yakin ingin menghapus') }} <strong>"{{ itemToDelete?.name }}"</strong>?
          </p>
        </div>
        <div class="flex items-center justify-center gap-2 pt-2">
          <button
            @click="showDeleteModal = false"
            class="px-4 py-2 rounded-xl text-gray-600 hover:bg-gray-100 font-bold text-xs transition"
          >
            {{ l('Cancel', 'Batal') }}
          </button>
          <button
            @click="executeDelete"
            :disabled="isDeleting"
            class="px-5 py-2 rounded-xl bg-rose-600 hover:bg-rose-700 text-white font-bold text-xs transition shadow-xs flex items-center gap-1.5"
          >
            <span v-if="isDeleting">{{ l('Deleting...', 'Menghapus...') }}</span>
            <span v-else>{{ l('Yes, Delete Data', 'Ya, Hapus Data') }}</span>
          </button>
        </div>
      </div>
    </div>

    <AuditTrailPanel entity-types="MainCategory,Category,SubCategory" />

  </div>
</template>
