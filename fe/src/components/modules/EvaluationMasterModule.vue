<script setup>
import { ref, computed, onMounted } from 'vue'
import {
  Award,
  Tags,
  Plus,
  Edit2,
  Trash2,
  Search,
  CheckCircle2,
  AlertCircle,
  X,
  Save
} from 'lucide-vue-next'
import apiClient from '@/api/client'
import SubpageHeader from '@/components/SubpageHeader.vue'
import { useI18n } from '@/i18n'
import AuditTrailPanel from '@/components/AuditTrailPanel.vue'
import { useConfirm } from '@/composables/useConfirm'

const { l, locale } = useI18n()
const { confirmAction } = useConfirm()

const emit = defineEmits(['back'])

const subTab = ref('questions') // 'questions' | 'categories'
const loading = ref(true)
const feedbackMsg = ref('')
const feedbackType = ref('success')

const categories = ref([])
const questions = ref([])
const searchQuery = ref('')
const filterCategoryId = ref('')

// Question Modal
const showQuestionModal = ref(false)
const editingQuestion = ref(null)
const isSavingQuestion = ref(false)
const qForm = ref({
  evaluation_category_id: '',
  code: '',
  question_en: '',
  question_id: '',
  sort_order: 1,
  is_active: true
})

// Category Modal
const showCategoryModal = ref(false)
const editingCategory = ref(null)
const isSavingCategory = ref(false)
const cForm = ref({
  code: '',
  name_en: '',
  name_id: '',
  color_tone: 'blue',
  sort_order: 1,
  is_active: true
})

async function fetchData() {
  loading.value = true
  try {
    const [catRes, qRes] = await Promise.all([
      apiClient.get('/evaluation-categories'),
      apiClient.get('/evaluation-questions')
    ])
    categories.value = catRes.data.categories || []
    questions.value = qRes.data.questions || []
  } catch (err) {
    feedbackType.value = 'error'
    feedbackMsg.value = err.response?.data?.message || l('Failed to load evaluation master data.', 'Gagal memuat data master evaluasi.')
  } finally {
    loading.value = false
  }
}

onMounted(() => {
  fetchData()
})

const filteredQuestions = computed(() => {
  return questions.value.filter(q => {
    if (filterCategoryId.value && Number(q.evaluation_category_id) !== Number(filterCategoryId.value)) {
      return false
    }
    if (searchQuery.value.trim()) {
      const s = searchQuery.value.toLowerCase()
      return (
        q.code?.toLowerCase().includes(s) ||
        q.question_en?.toLowerCase().includes(s) ||
        q.question_id?.toLowerCase().includes(s) ||
        q.category?.name_en?.toLowerCase().includes(s) ||
        q.category?.name_id?.toLowerCase().includes(s)
      )
    }
    return true
  })
})

const filteredCategories = computed(() => {
  if (!searchQuery.value.trim()) return categories.value
  const s = searchQuery.value.toLowerCase()
  return categories.value.filter(c =>
    c.code?.toLowerCase().includes(s) ||
    c.name_en?.toLowerCase().includes(s) ||
    c.name_id?.toLowerCase().includes(s)
  )
})

function toneBadgeClass(tone) {
  if (tone === 'amber') return 'bg-amber-50 text-amber-700 border-amber-200'
  if (tone === 'purple') return 'bg-purple-50 text-purple-700 border-purple-200'
  if (tone === 'emerald') return 'bg-emerald-50 text-emerald-700 border-emerald-200'
  if (tone === 'rose') return 'bg-rose-50 text-rose-700 border-rose-200'
  return 'bg-blue-50 text-[#0067AC] border-blue-200'
}

// Question CRUD
function openAddQuestion() {
  editingQuestion.value = null
  qForm.value = {
    evaluation_category_id: categories.value[0]?.id || '',
    code: '',
    question_en: '',
    question_id: '',
    sort_order: questions.value.length + 1,
    is_active: true
  }
  showQuestionModal.value = true
}

function openEditQuestion(q) {
  editingQuestion.value = q
  qForm.value = {
    evaluation_category_id: q.evaluation_category_id,
    code: q.code,
    question_en: q.question_en,
    question_id: q.question_id,
    sort_order: q.sort_order,
    is_active: Boolean(q.is_active)
  }
  showQuestionModal.value = true
}

async function saveQuestion() {
  const ok = await confirmAction({
    title: editingQuestion.value ? l('Save Question Changes?', 'Simpan Perubahan Pertanyaan?') : l('Save New Question?', 'Simpan Pertanyaan Baru?'),
    message: l('Are you sure you want to save this evaluation question?', 'Apakah Anda yakin ingin menyimpan pertanyaan evaluasi ini?'),
    confirmText: l('Yes, Save', 'Ya, Simpan')
  })
  if (!ok) return
  isSavingQuestion.value = true
  feedbackMsg.value = ''
  try {
    if (editingQuestion.value) {
      await apiClient.put(`/evaluation-questions/${editingQuestion.value.id}`, qForm.value)
      feedbackMsg.value = l('Evaluation question updated.', 'Pertanyaan evaluasi berhasil diperbarui.')
    } else {
      await apiClient.post('/evaluation-questions', qForm.value)
      feedbackMsg.value = l('Evaluation question added.', 'Pertanyaan evaluasi berhasil ditambahkan.')
    }
    feedbackType.value = 'success'
    showQuestionModal.value = false
    await fetchData()
  } catch (err) {
    feedbackType.value = 'error'
    feedbackMsg.value = err.response?.data?.message || l('Failed to save evaluation question.', 'Gagal menyimpan pertanyaan evaluasi.')
  } finally {
    isSavingQuestion.value = false
  }
}

async function deleteQuestion(q) {
  const ok = await confirmAction({
    title: l('Delete Evaluation Question?', 'Hapus Pertanyaan Evaluasi?'),
    message: l(`Delete evaluation question "${q.code}"?`, `Hapus pertanyaan evaluasi "${q.code}"?`),
    confirmText: l('Yes, Delete', 'Ya, Hapus'),
    variant: 'danger'
  })
  if (!ok) return
  try {
    await apiClient.delete(`/evaluation-questions/${q.id}`)
    feedbackType.value = 'success'
    feedbackMsg.value = l('Evaluation question deleted.', 'Pertanyaan evaluasi berhasil dihapus.')
    await fetchData()
  } catch (err) {
    feedbackType.value = 'error'
    feedbackMsg.value = err.response?.data?.message || l('Failed to delete evaluation question.', 'Gagal menghapus pertanyaan evaluasi.')
  }
}

// Category CRUD
function openAddCategory() {
  editingCategory.value = null
  cForm.value = {
    code: '',
    name_en: '',
    name_id: '',
    color_tone: 'blue',
    sort_order: categories.value.length + 1,
    is_active: true
  }
  showCategoryModal.value = true
}

function openEditCategory(c) {
  editingCategory.value = c
  cForm.value = {
    code: c.code,
    name_en: c.name_en,
    name_id: c.name_id,
    color_tone: c.color_tone || 'blue',
    sort_order: c.sort_order,
    is_active: Boolean(c.is_active)
  }
  showCategoryModal.value = true
}

async function saveCategory() {
  const ok = await confirmAction({
    title: editingCategory.value ? l('Save Category Changes?', 'Simpan Perubahan Kategori?') : l('Save New Category?', 'Simpan Kategori Baru?'),
    message: l('Are you sure you want to save this evaluation category?', 'Apakah Anda yakin ingin menyimpan kategori evaluasi ini?'),
    confirmText: l('Yes, Save', 'Ya, Simpan')
  })
  if (!ok) return
  isSavingCategory.value = true
  feedbackMsg.value = ''
  try {
    if (editingCategory.value) {
      await apiClient.put(`/evaluation-categories/${editingCategory.value.id}`, cForm.value)
      feedbackMsg.value = l('Evaluation category updated.', 'Kategori evaluasi berhasil diperbarui.')
    } else {
      await apiClient.post('/evaluation-categories', cForm.value)
      feedbackMsg.value = l('Evaluation category added.', 'Kategori evaluasi berhasil ditambahkan.')
    }
    feedbackType.value = 'success'
    showCategoryModal.value = false
    await fetchData()
  } catch (err) {
    feedbackType.value = 'error'
    feedbackMsg.value = err.response?.data?.message || l('Failed to save evaluation category.', 'Gagal menyimpan kategori evaluasi.')
  } finally {
    isSavingCategory.value = false
  }
}

async function deleteCategory(c) {
  const ok = await confirmAction({
    title: l('Delete Evaluation Category?', 'Hapus Kategori Evaluasi?'),
    message: l(`Delete evaluation category "${c.code}"?`, `Hapus kategori evaluasi "${c.code}"?`),
    confirmText: l('Yes, Delete', 'Ya, Hapus'),
    variant: 'danger'
  })
  if (!ok) return
  try {
    await apiClient.delete(`/evaluation-categories/${c.id}`)
    feedbackType.value = 'success'
    feedbackMsg.value = l('Evaluation category deleted.', 'Kategori evaluasi berhasil dihapus.')
    await fetchData()
  } catch (err) {
    feedbackType.value = 'error'
    feedbackMsg.value = err.response?.data?.message || l('Failed to delete evaluation category.', 'Gagal menghapus kategori evaluasi.')
  }
}
</script>

<template>
  <div class="flex flex-col gap-5">
    <SubpageHeader
      :title="$l('Evaluation Master & Categories', 'Master Evaluasi & Kategori Evaluasi')"
      :subtitle="$l('Manage Kirkpatrick L1 evaluation categories and questionnaire items (scale 1–4) used across classes and learner PWA.', 'Kelola kategori dan daftar pertanyaan evaluasi Kirkpatrick L1 (skala 1–4) untuk kelas dan portal peserta.')"
      :badge="$l('Master Data', 'Data Master')"
      :back-label="$l('Back', 'Kembali')"
      @back="emit('back')"
    >
      <template #actions>
        <button
          type="button"
          @click="subTab === 'questions' ? openAddQuestion() : openAddCategory()"
          class="px-4 py-2 rounded-full bg-[#0067AC] hover:bg-[#00558F] text-white text-xs font-bold shadow-xs transition flex items-center gap-1.5 cursor-pointer"
        >
          <Plus class="w-3.5 h-3.5" />
          <span>{{ subTab === 'questions' ? $l('Add Question', 'Tambah Pertanyaan') : $l('Add Category', 'Tambah Kategori') }}</span>
        </button>
      </template>
    </SubpageHeader>

    <!-- Feedback Alert -->
    <div
      v-if="feedbackMsg"
      class="p-3.5 rounded-2xl text-xs font-semibold flex items-center justify-between"
      :class="feedbackType === 'error' ? 'bg-rose-50 text-rose-700 border border-rose-200' : 'bg-emerald-50 text-emerald-800 border border-emerald-200'"
    >
      <div class="flex items-center gap-2">
        <AlertCircle v-if="feedbackType === 'error'" class="w-4 h-4 shrink-0" />
        <CheckCircle2 v-else class="w-4 h-4 shrink-0" />
        <span>{{ feedbackMsg }}</span>
      </div>
      <button type="button" @click="feedbackMsg = ''" class="font-bold cursor-pointer">&times;</button>
    </div>

    <!-- Sub-tabs & Filter Strip -->
    <div class="bg-white rounded-3xl p-4 border border-gray-100 shadow-2xs flex flex-col md:flex-row md:items-center justify-between gap-3">
      <div class="flex items-center gap-2">
        <button
          type="button"
          @click="subTab = 'questions'"
          class="px-4 py-2 rounded-full text-xs font-bold transition flex items-center gap-1.5 cursor-pointer"
          :class="subTab === 'questions' ? 'bg-[#0067AC] text-white shadow-xs' : 'bg-gray-100 text-gray-600 hover:bg-gray-200'"
        >
          <Award class="w-3.5 h-3.5" />
          <span>{{ $l('Evaluation Master', 'Master Evaluasi') }} ({{ questions.length }})</span>
        </button>
        <button
          type="button"
          @click="subTab = 'categories'"
          class="px-4 py-2 rounded-full text-xs font-bold transition flex items-center gap-1.5 cursor-pointer"
          :class="subTab === 'categories' ? 'bg-[#0067AC] text-white shadow-xs' : 'bg-gray-100 text-gray-600 hover:bg-gray-200'"
        >
          <Tags class="w-3.5 h-3.5" />
          <span>{{ $l('Evaluation Category Master', 'Master Kategori Evaluasi') }} ({{ categories.length }})</span>
        </button>
      </div>

      <div class="flex items-center gap-2 flex-wrap">
        <select
          v-if="subTab === 'questions'"
          v-model="filterCategoryId"
          class="bg-[#f8fafc] border border-gray-200 rounded-xl px-3 py-2 text-xs font-semibold text-gray-700 focus:outline-none focus:border-[#0067AC]"
        >
          <option value="">{{ $l('All Categories', 'Semua Kategori') }}</option>
          <option v-for="c in categories" :key="c.id" :value="c.id">
            {{ locale === 'id' ? c.name_id : c.name_en }} ({{ c.code }})
          </option>
        </select>

        <div class="relative w-64">
          <Search class="w-3.5 h-3.5 text-gray-400 absolute left-3 top-2.5 pointer-events-none" />
          <input
            v-model="searchQuery"
            type="text"
            :placeholder="$l('Search code or label...', 'Cari kode atau keterangan...')"
            class="w-full bg-[#f8fafc] border border-gray-200 rounded-xl pl-8 pr-3 py-2 text-xs focus:outline-none focus:border-[#0067AC]"
          />
        </div>
      </div>
    </div>

    <!-- Loading -->
    <div v-if="loading" class="bg-white rounded-3xl p-10 text-center text-xs text-gray-400 border border-gray-100">
      {{ $l('Loading evaluation master data...', 'Memuat data master evaluasi...') }}
    </div>

    <!-- SUB-TAB 1: MASTER EVALUASI (QUESTIONS) -->
    <div v-else-if="subTab === 'questions'" class="bg-white rounded-3xl p-5 border border-gray-100 shadow-2xs">
      <div class="overflow-x-auto border border-gray-100 rounded-2xl">
        <table class="w-full text-left text-xs">
          <thead class="bg-gray-50/80 text-gray-600 font-bold border-b border-gray-100">
            <tr>
              <th class="py-2.5 px-3 w-12 text-center whitespace-nowrap">No</th>
              <th class="py-2.5 px-3 whitespace-nowrap">{{ $l('Code', 'Kode') }}</th>
              <th class="py-2.5 px-3 whitespace-nowrap">{{ $l('Category', 'Kategori') }}</th>
              <th class="py-2.5 px-3">{{ $l('Question (EN)', 'Pertanyaan (EN)') }}</th>
              <th class="py-2.5 px-3">{{ $l('Question (ID)', 'Pertanyaan (ID)') }}</th>
              <th class="py-2.5 px-3 text-center whitespace-nowrap">{{ $l('Status', 'Status') }}</th>
              <th class="py-2.5 px-3 text-center whitespace-nowrap">{{ $l('Action', 'Aksi') }}</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-gray-100">
            <tr v-if="filteredQuestions.length === 0">
              <td colspan="7" class="py-8 text-center text-gray-400">
                {{ $l('No evaluation questions found.', 'Tidak ada pertanyaan evaluasi.') }}
              </td>
            </tr>
            <tr v-for="q in filteredQuestions" :key="q.id" class="hover:bg-gray-50/50">
              <td class="py-2.5 px-3 text-center font-mono text-gray-400">{{ q.sort_order }}</td>
              <td class="py-2.5 px-3 font-mono font-bold text-[#0067AC] whitespace-nowrap">{{ q.code }}</td>
              <td class="py-2.5 px-3 whitespace-nowrap">
                <span
                  class="px-2.5 py-0.5 rounded-full text-[10px] font-extrabold border uppercase"
                  :class="toneBadgeClass(q.category?.color_tone)"
                >
                  {{ locale === 'id' ? q.category?.name_id : q.category?.name_en }}
                </span>
              </td>
              <td class="py-2.5 px-3 text-gray-800">{{ q.question_en }}</td>
              <td class="py-2.5 px-3 text-gray-600">{{ q.question_id }}</td>
              <td class="py-2.5 px-3 text-center whitespace-nowrap">
                <span
                  class="px-2 py-0.5 rounded-full text-[10px] font-bold"
                  :class="q.is_active ? 'bg-emerald-50 text-emerald-700 border border-emerald-200' : 'bg-gray-100 text-gray-500'"
                >
                  {{ q.is_active ? $l('Active', 'Aktif') : $l('Inactive', 'Nonaktif') }}
                </span>
              </td>
              <td class="py-2.5 px-3 text-center whitespace-nowrap">
                <div class="inline-flex items-center gap-1">
                  <button type="button" @click="openEditQuestion(q)" class="p-1.5 rounded-lg text-[#0067AC] hover:bg-blue-50 cursor-pointer">
                    <Edit2 class="w-3.5 h-3.5" />
                  </button>
                  <button type="button" @click="deleteQuestion(q)" class="p-1.5 rounded-lg text-rose-500 hover:bg-rose-50 cursor-pointer">
                    <Trash2 class="w-3.5 h-3.5" />
                  </button>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <!-- SUB-TAB 2: MASTER KATEGORI EVALUASI -->
    <div v-else class="bg-white rounded-3xl p-5 border border-gray-100 shadow-2xs">
      <div class="overflow-x-auto border border-gray-100 rounded-2xl">
        <table class="w-full text-left text-xs">
          <thead class="bg-gray-50/80 text-gray-600 font-bold border-b border-gray-100">
            <tr>
              <th class="py-2.5 px-3 w-12 text-center whitespace-nowrap">No</th>
              <th class="py-2.5 px-3 whitespace-nowrap">{{ $l('Code', 'Kode') }}</th>
              <th class="py-2.5 px-3 whitespace-nowrap">{{ $l('Name (EN)', 'Nama (EN)') }}</th>
              <th class="py-2.5 px-3 whitespace-nowrap">{{ $l('Name (ID)', 'Nama (ID)') }}</th>
              <th class="py-2.5 px-3 text-center whitespace-nowrap">{{ $l('Questions', 'Pertanyaan') }}</th>
              <th class="py-2.5 px-3 text-center whitespace-nowrap">{{ $l('Status', 'Status') }}</th>
              <th class="py-2.5 px-3 text-center whitespace-nowrap">{{ $l('Action', 'Aksi') }}</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-gray-100">
            <tr v-if="filteredCategories.length === 0">
              <td colspan="7" class="py-8 text-center text-gray-400">
                {{ $l('No evaluation categories found.', 'Tidak ada kategori evaluasi.') }}
              </td>
            </tr>
            <tr v-for="c in filteredCategories" :key="c.id" class="hover:bg-gray-50/50">
              <td class="py-2.5 px-3 text-center font-mono text-gray-400">{{ c.sort_order }}</td>
              <td class="py-2.5 px-3 whitespace-nowrap">
                <span class="px-2.5 py-0.5 rounded-full text-[10px] font-extrabold border uppercase" :class="toneBadgeClass(c.color_tone)">
                  {{ c.code }}
                </span>
              </td>
              <td class="py-2.5 px-3 font-bold text-gray-900">{{ c.name_en }}</td>
              <td class="py-2.5 px-3 font-semibold text-gray-700">{{ c.name_id }}</td>
              <td class="py-2.5 px-3 text-center font-mono font-bold text-[#0067AC]">{{ c.questions_count ?? 0 }}</td>
              <td class="py-2.5 px-3 text-center whitespace-nowrap">
                <span
                  class="px-2 py-0.5 rounded-full text-[10px] font-bold"
                  :class="c.is_active ? 'bg-emerald-50 text-emerald-700 border border-emerald-200' : 'bg-gray-100 text-gray-500'"
                >
                  {{ c.is_active ? $l('Active', 'Aktif') : $l('Inactive', 'Nonaktif') }}
                </span>
              </td>
              <td class="py-2.5 px-3 text-center whitespace-nowrap">
                <div class="inline-flex items-center gap-1">
                  <button type="button" @click="openEditCategory(c)" class="p-1.5 rounded-lg text-[#0067AC] hover:bg-blue-50 cursor-pointer">
                    <Edit2 class="w-3.5 h-3.5" />
                  </button>
                  <button type="button" @click="deleteCategory(c)" class="p-1.5 rounded-lg text-rose-500 hover:bg-rose-50 cursor-pointer">
                    <Trash2 class="w-3.5 h-3.5" />
                  </button>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <!-- Modal: Add/Edit Evaluation Question -->
    <div v-if="showQuestionModal" class="fixed inset-0 z-50 overflow-y-auto flex items-center justify-center p-4">
      <div class="fixed inset-0 bg-slate-950/60 backdrop-blur-xs" @click="showQuestionModal = false"></div>
      <form @submit.prevent="saveQuestion" class="relative bg-white rounded-3xl max-w-lg w-full p-6 shadow-2xl border border-gray-100 flex flex-col gap-4 z-10">
        <div class="flex items-center justify-between pb-3 border-b border-gray-100">
          <h3 class="font-extrabold text-sm text-[#002855]">
            {{ editingQuestion ? $l('Edit Evaluation Question', 'Ubah Pertanyaan Evaluasi') : $l('Add Evaluation Question', 'Tambah Pertanyaan Evaluasi') }}
          </h3>
          <button type="button" @click="showQuestionModal = false" class="w-8 h-8 rounded-full bg-gray-100 flex items-center justify-center text-gray-500 cursor-pointer">
            <X class="w-4 h-4" />
          </button>
        </div>

        <div class="space-y-3 text-xs">
          <div class="grid grid-cols-2 gap-3">
            <div>
              <label class="block font-bold text-gray-700 mb-1">{{ $l('Category *', 'Kategori *') }}</label>
              <select v-model="qForm.evaluation_category_id" required class="w-full rounded-xl border border-gray-200 px-3 py-2 bg-[#f8fafc]">
                <option v-for="c in categories" :key="c.id" :value="c.id">
                  {{ locale === 'id' ? c.name_id : c.name_en }} ({{ c.code }})
                </option>
              </select>
            </div>
            <div>
              <label class="block font-bold text-gray-700 mb-1">{{ $l('Code *', 'Kode *') }}</label>
              <input v-model="qForm.code" type="text" required placeholder="M1 / P1 / KP1" class="w-full rounded-xl border border-gray-200 px-3 py-2 font-mono uppercase" />
            </div>
          </div>

          <div>
            <label class="block font-bold text-gray-700 mb-1">{{ $l('Question (English) *', 'Pertanyaan (Inggris) *') }}</label>
            <textarea v-model="qForm.question_en" rows="2" required class="w-full rounded-xl border border-gray-200 px-3 py-2"></textarea>
          </div>

          <div>
            <label class="block font-bold text-gray-700 mb-1">{{ $l('Question (Indonesian) *', 'Pertanyaan (Indonesia) *') }}</label>
            <textarea v-model="qForm.question_id" rows="2" required class="w-full rounded-xl border border-gray-200 px-3 py-2"></textarea>
          </div>

          <div class="grid grid-cols-2 gap-3 items-center">
            <div>
              <label class="block font-bold text-gray-700 mb-1">{{ $l('Sort Order', 'Urutan') }}</label>
              <input v-model.number="qForm.sort_order" type="number" min="1" class="w-full rounded-xl border border-gray-200 px-3 py-2 font-mono" />
            </div>
            <label class="flex items-center gap-2 pt-4 font-semibold text-gray-700 cursor-pointer">
              <input v-model="qForm.is_active" type="checkbox" class="rounded text-[#0067AC]" />
              <span>{{ $l('Active', 'Aktif') }}</span>
            </label>
          </div>
        </div>

        <div class="flex items-center justify-end gap-2 pt-3 border-t border-gray-100">
          <button type="button" @click="showQuestionModal = false" class="px-4 py-2 rounded-full bg-gray-100 text-xs font-semibold text-gray-600 cursor-pointer">
            {{ $t('common.cancel') }}
          </button>
          <button type="submit" :disabled="isSavingQuestion" class="px-5 py-2 rounded-full bg-[#0067AC] hover:bg-[#00528c] text-white text-xs font-bold flex items-center gap-1.5 cursor-pointer disabled:opacity-50">
            <Save class="w-3.5 h-3.5" />
            <span>{{ isSavingQuestion ? $l('Saving...', 'Menyimpan...') : $t('common.save') }}</span>
          </button>
        </div>
      </form>
    </div>

    <!-- Modal: Add/Edit Evaluation Category -->
    <div v-if="showCategoryModal" class="fixed inset-0 z-50 overflow-y-auto flex items-center justify-center p-4">
      <div class="fixed inset-0 bg-slate-950/60 backdrop-blur-xs" @click="showCategoryModal = false"></div>
      <form @submit.prevent="saveCategory" class="relative bg-white rounded-3xl max-w-md w-full p-6 shadow-2xl border border-gray-100 flex flex-col gap-4 z-10">
        <div class="flex items-center justify-between pb-3 border-b border-gray-100">
          <h3 class="font-extrabold text-sm text-[#002855]">
            {{ editingCategory ? $l('Edit Evaluation Category', 'Ubah Kategori Evaluasi') : $l('Add Evaluation Category', 'Tambah Kategori Evaluasi') }}
          </h3>
          <button type="button" @click="showCategoryModal = false" class="w-8 h-8 rounded-full bg-gray-100 flex items-center justify-center text-gray-500 cursor-pointer">
            <X class="w-4 h-4" />
          </button>
        </div>

        <div class="space-y-3 text-xs">
          <div class="grid grid-cols-2 gap-3">
            <div>
              <label class="block font-bold text-gray-700 mb-1">{{ $l('Category Code *', 'Kode Kategori *') }}</label>
              <input v-model="cForm.code" type="text" required placeholder="MATERI / PENGAJAR" class="w-full rounded-xl border border-gray-200 px-3 py-2 font-mono uppercase" />
            </div>
            <div>
              <label class="block font-bold text-gray-700 mb-1">{{ $l('Badge Tone', 'Warna Lencana') }}</label>
              <select v-model="cForm.color_tone" class="w-full rounded-xl border border-gray-200 px-3 py-2 bg-[#f8fafc]">
                <option value="blue">Blue</option>
                <option value="amber">Amber</option>
                <option value="purple">Purple</option>
                <option value="emerald">Emerald</option>
                <option value="rose">Rose</option>
              </select>
            </div>
          </div>

          <div>
            <label class="block font-bold text-gray-700 mb-1">{{ $l('Name (English) *', 'Nama (Inggris) *') }}</label>
            <input v-model="cForm.name_en" type="text" required class="w-full rounded-xl border border-gray-200 px-3 py-2" />
          </div>

          <div>
            <label class="block font-bold text-gray-700 mb-1">{{ $l('Name (Indonesian) *', 'Nama (Indonesia) *') }}</label>
            <input v-model="cForm.name_id" type="text" required class="w-full rounded-xl border border-gray-200 px-3 py-2" />
          </div>

          <div class="grid grid-cols-2 gap-3 items-center">
            <div>
              <label class="block font-bold text-gray-700 mb-1">{{ $l('Sort Order', 'Urutan') }}</label>
              <input v-model.number="cForm.sort_order" type="number" min="1" class="w-full rounded-xl border border-gray-200 px-3 py-2 font-mono" />
            </div>
            <label class="flex items-center gap-2 pt-4 font-semibold text-gray-700 cursor-pointer">
              <input v-model="cForm.is_active" type="checkbox" class="rounded text-[#0067AC]" />
              <span>{{ $l('Active', 'Aktif') }}</span>
            </label>
          </div>
        </div>

        <div class="flex items-center justify-end gap-2 pt-3 border-t border-gray-100">
          <button type="button" @click="showCategoryModal = false" class="px-4 py-2 rounded-full bg-gray-100 text-xs font-semibold text-gray-600 cursor-pointer">
            {{ $t('common.cancel') }}
          </button>
          <button type="submit" :disabled="isSavingCategory" class="px-5 py-2 rounded-full bg-[#0067AC] hover:bg-[#00528c] text-white text-xs font-bold flex items-center gap-1.5 cursor-pointer disabled:opacity-50">
            <Save class="w-3.5 h-3.5" />
            <span>{{ isSavingCategory ? $l('Saving...', 'Menyimpan...') : $t('common.save') }}</span>
          </button>
        </div>
      </form>
    </div>
    <AuditTrailPanel entity-types="EvaluationCategory,EvaluationQuestion" />
  </div>
</template>
