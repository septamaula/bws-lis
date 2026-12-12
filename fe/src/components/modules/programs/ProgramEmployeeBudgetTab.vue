<script setup>
import { ref, computed, watch, onMounted } from 'vue'
import {
  Wallet,
  Users,
  Save,
  RefreshCw,
  CheckCircle2,
  AlertCircle,
  X,
  GraduationCap,
  Copy
} from 'lucide-vue-next'
import apiClient from '@/api/client'
import AppNumberInput from '@/components/AppNumberInput.vue'
import { useI18n } from '@/i18n'
import { useConfirm } from '@/composables/useConfirm'

const { l, locale } = useI18n()
const { confirmAction } = useConfirm()

const props = defineProps({
  programId: {
    type: [Number, String],
    required: true
  },
  // Used as a reactive refresh trigger whenever Tab 1 / Tab 2 changes schema or enrollments
  refreshKey: {
    type: [Number, String],
    default: 0
  }
})

const emit = defineEmits(['budget-updated'])

const loading = ref(true)
const saving = ref(false)
const feedback = ref({ type: '', message: '' })

const schema = ref([]) // [{ key, label_en, label_id, is_custom, program_budget_item_id }]
const classes = ref([]) // [{ id, class_code, batch_name, enrollments: [{ class_enrollment_id, nik, participant_name, position, budgets: {} }] }]
const summary = ref({
  bulky_total: 0,
  employee_total: 0,
  grand_total: 0,
  per_key: {}
})

const selectedClassId = ref('ALL')
const quickFillKey = ref('')
const quickFillAmount = ref(0)

function formatRupiah(num) {
  return new Intl.NumberFormat('id-ID', {
    style: 'currency',
    currency: 'IDR',
    maximumFractionDigits: 0
  }).format(Number(num || 0))
}

function colLabel(col) {
  return locale.value === 'en' ? col.label_en : col.label_id
}

async function fetchEmployeeBudgets() {
  loading.value = true
  try {
    const { data } = await apiClient.get(`/programs/${props.programId}/employee-budgets`)
    schema.value = data.schema || []
    classes.value = data.classes || []
    summary.value = data.summary || summary.value
    if (!quickFillKey.value && schema.value.length > 0) {
      quickFillKey.value = schema.value[0].key
    }
  } catch (err) {
    feedback.value = {
      type: 'error',
      message: err.response?.data?.message || l('Failed to load employee budget matrix.', 'Gagal memuat anggaran per karyawan.')
    }
  } finally {
    loading.value = false
  }
}

watch(
  () => [props.programId, props.refreshKey],
  () => {
    if (props.programId) {
      fetchEmployeeBudgets()
    }
  }
)

const visibleClasses = computed(() => {
  if (selectedClassId.value === 'ALL') return classes.value
  return classes.value.filter(c => Number(c.id) === Number(selectedClassId.value))
})

const totalEnrolledStudents = computed(() =>
  classes.value.reduce((acc, c) => acc + (c.enrollments?.length || 0), 0)
)

// Live calculation from current edited table cells
const liveEmployeeTotalsByKey = computed(() => {
  const map = {}
  schema.value.forEach(col => {
    map[col.key] = 0
  })
  classes.value.forEach(cls => {
    (cls.enrollments || []).forEach(enroll => {
      schema.value.forEach(col => {
        map[col.key] += Number(enroll.budgets?.[col.key] || 0)
      })
    })
  })
  return map
})

const liveEmployeeGrandTotal = computed(() =>
  Object.values(liveEmployeeTotalsByKey.value).reduce((acc, v) => acc + Number(v || 0), 0)
)

const liveCombinedGrandTotal = computed(() =>
  Number(summary.value.bulky_total || 0) + liveEmployeeGrandTotal.value
)

function getEnrollmentRowTotal(enroll) {
  return schema.value.reduce((acc, col) => acc + Number(enroll.budgets?.[col.key] || 0), 0)
}

function getClassTotal(cls) {
  return (cls.enrollments || []).reduce((acc, e) => acc + getEnrollmentRowTotal(e), 0)
}

function applyQuickFillToVisible() {
  if (!quickFillKey.value) return
  const amt = Number(quickFillAmount.value || 0)
  visibleClasses.value.forEach(cls => {
    (cls.enrollments || []).forEach(enroll => {
      if (!enroll.budgets) enroll.budgets = {}
      enroll.budgets[quickFillKey.value] = amt
    })
  })
}

async function saveEmployeeBudgets() {
  const ok = await confirmAction({
    title: l('Save Employee Budgets?', 'Simpan Anggaran Peserta?'),
    message: l('Are you sure you want to save the per-employee budget breakdown?', 'Apakah Anda yakin ingin menyimpan rincian anggaran per peserta ini?'),
    confirmText: l('Yes, Save', 'Ya, Simpan')
  })
  if (!ok) return
  saving.value = true
  feedback.value = { type: '', message: '' }

  try {
    const rows = []
    classes.value.forEach(cls => {
      (cls.enrollments || []).forEach(enroll => {
        rows.push({
          class_enrollment_id: enroll.class_enrollment_id,
          budgets: enroll.budgets || {}
        })
      })
    })

    const { data } = await apiClient.put(`/programs/${props.programId}/employee-budgets`, { rows })
    schema.value = data.schema || schema.value
    classes.value = data.classes || classes.value
    summary.value = data.summary || summary.value

    feedback.value = {
      type: 'success',
      message: data.message || l('Per-employee budgets saved and summarized to Program RAB.', 'Anggaran per karyawan berhasil disimpan dan dirangkum ke RAB Program.')
    }

    emit('budget-updated', {
      program: data.program || null,
      summary: data.summary || null
    })
  } catch (err) {
    feedback.value = {
      type: 'error',
      message: err.response?.data?.message || l('Failed to save employee budgets.', 'Gagal menyimpan anggaran per karyawan.')
    }
  } finally {
    saving.value = false
  }
}

onMounted(() => {
  fetchEmployeeBudgets()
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
      <button type="button" @click="feedback = { type: '', message: '' }" class="cursor-pointer"><X class="w-4 h-4" /></button>
    </div>

    <!-- Summary Strip: Tab 1 Bulky + Tab 3 Per-Employee = Total Program RAB -->
    <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
      <div class="bg-white rounded-2xl p-4 border border-gray-200/80 shadow-2xs">
        <p class="text-[11px] font-bold uppercase text-gray-500">{{ $l('Bulky Budget (Front Tab)', 'Anggaran Bulky (Tab Depan)') }}</p>
        <p class="text-xl font-extrabold font-mono text-gray-900 mt-1">{{ formatRupiah(summary.bulky_total) }}</p>
        <p class="text-[10px] text-gray-400 mt-0.5">{{ $l('Program-level direct input', 'Input langsung tingkat program') }}</p>
      </div>

      <div class="bg-white rounded-2xl p-4 border border-blue-200 shadow-2xs">
        <p class="text-[11px] font-bold uppercase text-[#0067AC]">{{ $l('Per-Employee Budget (This Tab)', 'Anggaran Per Karyawan (Tab Ini)') }}</p>
        <p class="text-xl font-extrabold font-mono text-[#0067AC] mt-1">{{ formatRupiah(liveEmployeeGrandTotal) }}</p>
        <p class="text-[10px] text-gray-500 mt-0.5">{{ totalEnrolledStudents }} {{ $l('enrolled participants across', 'peserta di') }} {{ classes.length }} {{ $l('batches', 'batch kelas') }}</p>
      </div>

      <div class="bg-[#EBF4FC] rounded-2xl p-4 border border-blue-300 shadow-2xs">
        <p class="text-[11px] font-bold uppercase text-[#002855]">{{ $l('Combined Program RAB Summary', 'Total Summary RAB Program') }}</p>
        <p class="text-xl font-extrabold font-mono text-[#002855] mt-1">{{ formatRupiah(liveCombinedGrandTotal) }}</p>
        <p class="text-[10px] text-[#0067AC] font-semibold mt-0.5">{{ $l('Auto-synced to Tab 1 RAB Summary', 'Otomatis terakumulasi di Tab Depan') }}</p>
      </div>
    </div>

    <!-- Toolbar: Class Filter, Quick-Fill Helper & Save Button -->
    <div class="bg-white rounded-3xl p-5 border border-gray-200/80 shadow-2xs flex flex-col lg:flex-row lg:items-center justify-between gap-4">
      <div class="flex flex-wrap items-center gap-3 text-xs">
        <div>
          <label class="block text-[10px] font-bold uppercase text-gray-500 mb-1">{{ $l('Filter Class Batch', 'Filter Batch Kelas') }}</label>
          <select
            v-model="selectedClassId"
            class="px-3 py-2 rounded-xl bg-gray-50 border border-gray-200 font-semibold text-gray-800 focus:border-[#0067AC] focus:outline-none"
          >
            <option value="ALL">{{ $l('All Class Batches', 'Semua Batch Kelas') }} ({{ classes.length }})</option>
            <option v-for="c in classes" :key="c.id" :value="c.id">{{ c.class_code }} — {{ c.batch_name }}</option>
          </select>
        </div>

        <!-- Quick Fill Per-Employee Column -->
        <div v-if="classes.length > 0 && totalEnrolledStudents > 0" class="flex flex-wrap items-end gap-2 pl-0 lg:pl-3 lg:border-l border-gray-200">
          <div>
            <label class="block text-[10px] font-bold uppercase text-gray-500 mb-1">{{ $l('Quick Fill Component', 'Isi Cepat Komponen') }}</label>
            <select
              v-model="quickFillKey"
              class="px-3 py-2 rounded-xl bg-gray-50 border border-gray-200 font-semibold text-gray-800 focus:border-[#0067AC] focus:outline-none max-w-[200px]"
            >
              <option v-for="col in schema" :key="col.key" :value="col.key">{{ colLabel(col) }}</option>
            </select>
          </div>
          <div class="w-40">
            <label class="block text-[10px] font-bold uppercase text-gray-500 mb-1">{{ $l('Amount / Student', 'Nominal / Murid') }}</label>
            <AppNumberInput v-model="quickFillAmount" prefix="Rp" size="sm" align="right" placeholder="0" />
          </div>
          <button
            type="button"
            @click="applyQuickFillToVisible"
            class="px-3.5 py-2 rounded-xl bg-gray-100 hover:bg-[#EBF4FC] text-gray-800 hover:text-[#0067AC] font-bold transition flex items-center gap-1.5 cursor-pointer"
          >
            <Copy class="w-3.5 h-3.5" />
            <span>{{ $l('Apply to Visible', 'Terapkan ke Daftar') }}</span>
          </button>
        </div>
      </div>

      <div class="flex items-center gap-2 self-start lg:self-end shrink-0">
        <button
          type="button"
          @click="fetchEmployeeBudgets"
          class="px-3.5 py-2 rounded-xl border border-gray-300 text-xs font-bold text-gray-600 hover:bg-gray-50 flex items-center gap-1.5 cursor-pointer"
        >
          <RefreshCw class="w-3.5 h-3.5" :class="{ 'animate-spin': loading }" />
          <span>{{ $l('Refresh', 'Muat Ulang') }}</span>
        </button>

        <button
          type="button"
          :disabled="saving || totalEnrolledStudents === 0"
          @click="saveEmployeeBudgets"
          class="px-5 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold flex items-center gap-1.5 shadow-sm disabled:opacity-50 cursor-pointer"
        >
          <Save class="w-4 h-4" />
          <span>{{ saving ? $l('Saving...', 'Menyimpan...') : $l('Save Employee Budgets', 'Simpan Budget Karyawan') }}</span>
        </button>
      </div>
    </div>

    <div v-if="loading" class="bg-white rounded-3xl p-10 text-center text-xs text-gray-500 border border-gray-100">
      {{ $l('Loading budget structure and enrolled employees...', 'Memuat komponen budget & daftar karyawan di tiap kelas...') }}
    </div>

    <div v-else-if="classes.length === 0 || totalEnrolledStudents === 0" class="bg-white rounded-3xl p-10 text-center border border-gray-200/80 space-y-2">
      <GraduationCap class="w-8 h-8 text-gray-300 mx-auto" />
      <p class="text-sm font-bold text-gray-700">
        {{ classes.length === 0
          ? $l('No class batches created yet.', 'Belum ada kelas yang dibuat pada program ini.')
          : $l('No employees enrolled in class batches yet.', 'Belum ada karyawan terdaftar di dalam batch kelas.') }}
      </p>
      <p class="text-xs text-gray-500">
        {{ $l('Create a Class batch and enroll students in the Class tab first to allocate budgets per employee.', 'Buat Class dan masukkan peserta terlebih dahulu di tab Class untuk menginput budget per karyawan.') }}
      </p>
    </div>

    <!-- Class Batch Tables -->
    <div v-else class="space-y-6">
      <div
        v-for="cls in visibleClasses"
        :key="cls.id"
        class="bg-white rounded-3xl border border-gray-200/80 shadow-xs overflow-hidden"
      >
        <div class="px-6 py-4 bg-[#F8FAFC] border-b border-gray-200 flex flex-col sm:flex-row sm:items-center justify-between gap-2">
          <div>
            <div class="flex items-center gap-2">
              <span class="font-mono text-xs font-bold px-2.5 py-0.5 rounded-full bg-[#EBF4FC] text-[#0067AC]">{{ cls.class_code }}</span>
              <span class="text-xs font-semibold text-gray-500">{{ cls.method }} • {{ cls.enrollments.length }} {{ $l('Students', 'Murid') }}</span>
            </div>
            <h4 class="text-sm font-extrabold text-gray-900 mt-1">{{ cls.batch_name }}</h4>
          </div>
          <div class="text-right">
            <span class="text-[10px] font-bold uppercase text-gray-500 block">{{ $l('Batch Per-Employee Subtotal', 'Subtotal Batch Ini') }}</span>
            <span class="text-base font-extrabold font-mono text-[#0067AC]">{{ formatRupiah(getClassTotal(cls)) }}</span>
          </div>
        </div>

        <div v-if="cls.enrollments.length === 0" class="p-6 text-center text-xs text-gray-400">
          {{ $l('No students enrolled in this batch yet.', 'Belum ada peserta di batch ini.') }}
        </div>

        <div v-else class="overflow-x-auto">
          <table class="w-full text-left border-collapse text-xs">
            <thead>
              <tr class="bg-gray-50 text-[10px] font-bold text-gray-600 uppercase tracking-wider border-b border-gray-200">
                <th class="py-3 px-3 w-10 text-center sticky left-0 bg-gray-50 z-10">No</th>
                <th class="py-3 px-3 min-w-[190px] sticky left-10 bg-gray-50 z-10 border-r border-gray-200">
                  {{ $l('Employee / Student', 'Karyawan / Peserta') }}
                </th>
                <th
                  v-for="col in schema"
                  :key="col.key"
                  class="py-3 px-2.5 min-w-[155px]"
                >
                  <div class="flex items-center gap-1">
                    <span class="w-1.5 h-1.5 rounded-full shrink-0" :class="col.is_custom ? 'bg-emerald-500' : 'bg-[#0067AC]'"></span>
                    <span class="truncate" :title="colLabel(col)">{{ colLabel(col) }}</span>
                  </div>
                </th>
                <th class="py-3 px-3 min-w-[140px] text-right bg-blue-50/60 text-[#002855]">
                  {{ $l('Row Total', 'Total Karyawan') }}
                </th>
              </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
              <tr v-for="(enroll, idx) in cls.enrollments" :key="enroll.class_enrollment_id" class="hover:bg-blue-50/15">
                <td class="py-2.5 px-3 text-center font-mono text-gray-400 sticky left-0 bg-white">{{ idx + 1 }}</td>
                <td class="py-2.5 px-3 sticky left-10 bg-white border-r border-gray-100">
                  <p class="font-bold text-gray-900 truncate max-w-[180px]">{{ enroll.participant_name }}</p>
                  <p class="text-[10px] text-gray-500 font-mono truncate max-w-[180px]">{{ enroll.nik }} • {{ enroll.position }}</p>
                </td>
                <td
                  v-for="col in schema"
                  :key="col.key"
                  class="py-2 px-2"
                >
                  <AppNumberInput
                    v-model="enroll.budgets[col.key]"
                    prefix="Rp"
                    size="sm"
                    align="right"
                    placeholder="0"
                  />
                </td>
                <td class="py-2.5 px-3 text-right font-mono font-extrabold text-[#002855] bg-blue-50/30 whitespace-nowrap">
                  {{ formatRupiah(getEnrollmentRowTotal(enroll)) }}
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </div>
  </div>
</template>
