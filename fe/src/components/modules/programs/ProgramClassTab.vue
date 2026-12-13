<script setup>
import { ref, computed, onMounted } from 'vue'
import {
  Plus,
  Calendar,
  Clock,
  Users,
  MapPin,
  CheckCircle2,
  AlertCircle,
  X,
  Save,
  Eye,
  GraduationCap,
  Search,
  Briefcase,
  Award,
  CheckSquare,
  UserCheck,
  Edit2
} from 'lucide-vue-next'
import apiClient from '@/api/client'
import { useI18n } from '@/i18n'
import { useConfirm } from '@/composables/useConfirm'

const { l, locale } = useI18n()
const { confirmAction } = useConfirm()

const props = defineProps({
  program: {
    type: Object,
    required: true
  }
})

const emit = defineEmits(['refresh-program', 'open-class-detail'])

const classes = computed(() => props.program?.classes || [])

const isOpenForAll = computed(() => (props.program?.execution_type || 'BATCH') === 'OPEN_FOR_ALL')

const totalQuota = computed(() =>
  classes.value.reduce((acc, c) => acc + Number(c.max_quota || 0), 0)
)
const totalEnrolled = computed(() =>
  classes.value.reduce((acc, c) => acc + Number(c.enrollments_count ?? c.enrolled_count ?? 0), 0)
)

const showCreateForm = ref(false)
const isSubmitting = ref(false)
const feedback = ref({ type: '', message: '' })

// Optional master karyawan list for initial student selection
const karyawans = ref([])
const loadingKaryawan = ref(false)
const studentSearch = ref('')
const selectedParticipantNiks = ref([])

// Locations & Facilitators options from masters
const masterLocations = ref([])
const masterFacilitators = ref([])

// Master Pengguna (Users) for Class PIC (multiple allowed)
const masterUsers = ref([])
const loadingUsers = ref(false)
const picSearch = ref('')
const showPicModal = ref(false)
const picEditTarget = ref(null)
const picEditIds = ref([])
const picEditSearch = ref('')
const savingPic = ref(false)

const methodOptions = [
  { value: 'In-Classroom', label: 'In-Classroom (Tatap Muka)' },
  { value: 'Virtual', label: 'Virtual (Live Webinar / Zoom)' },
  { value: 'Hybrid', label: 'Hybrid (ELAPSE + In-Classroom)' },
  { value: 'E-Learning', label: 'E-Learning (Self-Paced ELAPSE)' }
]

const form = ref({
  batch_name: '',
  class_code: '',
  method: 'In-Classroom',
  start_date: '',
  end_date: '',
  daily_schedule: '08:30 - 16:30 WIB',
  duration_hours: 8,
  duration_days: 1,
  location_or_url: '',
  trainer_name: '',
  pic_user_ids: [],
  max_quota: 25,
  passing_grade: 70,
  notes: ''
})

function calcInclusiveDays(start, end) {
  if (!start || !end) return 1
  const s = new Date(`${String(start).substring(0, 10)}T00:00:00`)
  const e = new Date(`${String(end).substring(0, 10)}T00:00:00`)
  if (Number.isNaN(s.getTime()) || Number.isNaN(e.getTime()) || e < s) return 1
  return Math.max(1, Math.round((e - s) / 86400000) + 1)
}

function buildDefaultBatchForm() {
  const progTitle = props.program?.title || 'Program Pelatihan'
  const startDate = props.program?.start_date ? String(props.program.start_date).substring(0, 10) : new Date().toISOString().substring(0, 10)
  const endDate = props.program?.end_date ? String(props.program.end_date).substring(0, 10) : startDate
  const defaultDays = Number(props.program?.duration_days || calcInclusiveDays(startDate, endDate))
  const defaultHours = Number(props.program?.duration_hours || defaultDays * 8)

  form.value = {
    batch_name: progTitle,
    class_code: '',
    method: props.program?.method || 'In-Classroom',
    start_date: startDate,
    end_date: endDate,
    daily_schedule: '08:30 - 16:30 WIB',
    duration_hours: defaultHours,
    duration_days: defaultDays,
    location_or_url: props.program?.location || 'BWS Corporate Learning Center',
    trainer_name: props.program?.facilitator || 'Tim Fasilitator BWS',
    pic_user_ids: [],
    max_quota: isOpenForAll.value ? null : Number(props.program?.target_participants_count || 25),
    is_unlimited: isOpenForAll.value,
    passing_grade: Number(props.program?.passing_grade || 70),
    notes: ''
  }
  selectedParticipantNiks.value = []
  studentSearch.value = ''
}

function onBatchDatesChange() {
  form.value.duration_days = calcInclusiveDays(form.value.start_date, form.value.end_date)
}

async function ensureMasterUsersLoaded() {
  if (masterUsers.value.length > 0) return
  loadingUsers.value = true
  try {
    const resUsers = await apiClient.get('/users').catch(() => ({ data: { users: [] } }))
    masterUsers.value = (resUsers.data?.users || []).filter(u => u.is_active !== false)
  } finally {
    loadingUsers.value = false
  }
}

async function openCreatePanel() {
  buildDefaultBatchForm()
  picSearch.value = ''
  showCreateForm.value = true
  feedback.value = { type: '', message: '' }

  ensureMasterUsersLoaded()

  if (karyawans.value.length === 0) {
    loadingKaryawan.value = true
    try {
      const [resKar, resLoc, resFac] = await Promise.all([
        apiClient.get('/karyawan').catch(() => ({ data: { karyawans: [] } })),
        apiClient.get('/training-locations').catch(() => ({ data: { locations: [] } })),
        apiClient.get('/facilitators').catch(() => ({ data: { facilitators: [] } }))
      ])
      karyawans.value = (resKar.data?.karyawans || []).filter(k => k.is_active !== false && k.st_kerja !== 'NONAKTIF')
      masterLocations.value = resLoc.data?.locations || []
      masterFacilitators.value = resFac.data?.facilitators || []
    } finally {
      loadingKaryawan.value = false
    }
  }
}

const targetPositions = computed(() =>
  Array.isArray(props.program?.target_positions) ? props.program.target_positions : []
)

const targetCompetencies = computed(() =>
  Array.isArray(props.program?.competencies) ? props.program.competencies : []
)

const matchingTargetKaryawans = computed(() => {
  if (targetPositions.value.length === 0) return []
  return karyawans.value.filter(k => targetPositions.value.includes(k.jabatan))
})

const filteredKaryawans = computed(() => {
  const q = studentSearch.value.trim().toLowerCase()

  let list = karyawans.value
  if (q) {
    list = list.filter(k =>
      k.nama?.toLowerCase().includes(q) ||
      k.nik?.toLowerCase().includes(q) ||
      k.jabatan?.toLowerCase().includes(q) ||
      k.departemen?.toLowerCase().includes(q)
    )
  }

  // Sort employees whose jabatan matches program target_positions to the top
  if (targetPositions.value.length > 0) {
    list = [...list].sort((a, b) => {
      const aMatch = targetPositions.value.includes(a.jabatan) ? 0 : 1
      const bMatch = targetPositions.value.includes(b.jabatan) ? 0 : 1
      return aMatch - bMatch
    })
  }
  return list
})

function competencyLevelBadgeClass(level) {
  switch (Number(level)) {
    case 1: return 'bg-sky-50 text-sky-700 border-sky-200'
    case 2: return 'bg-emerald-50 text-emerald-700 border-emerald-200'
    case 3: return 'bg-amber-50 text-amber-800 border-amber-200'
    case 4: return 'bg-purple-50 text-purple-800 border-purple-200'
    default: return 'bg-gray-50 text-gray-700 border-gray-200'
  }
}

function selectAllKaryawan() {
  const niks = filteredKaryawans.value.map(k => k.nik).filter(Boolean)
  const merged = Array.from(new Set([...selectedParticipantNiks.value, ...niks]))
  if (isOpenForAll.value || form.value.is_unlimited) {
    selectedParticipantNiks.value = merged
    return
  }
  if (merged.length > Number(form.value.max_quota || 0)) {
    form.value.max_quota = Math.min(5000, merged.length)
  }
  selectedParticipantNiks.value = merged.slice(0, Number(form.value.max_quota || 5000))
}

function selectAllByTargetJabatan() {
  const niks = matchingTargetKaryawans.value.map(k => k.nik).filter(Boolean)
  if (niks.length === 0) return
  const merged = Array.from(new Set([...selectedParticipantNiks.value, ...niks]))
  if (isOpenForAll.value || form.value.is_unlimited) {
    selectedParticipantNiks.value = merged
    return
  }
  if (merged.length > Number(form.value.max_quota || 0)) {
    form.value.max_quota = Math.min(5000, merged.length)
  }
  selectedParticipantNiks.value = merged.slice(0, Number(form.value.max_quota || 5000))
}

function clearSelectedParticipants() {
  selectedParticipantNiks.value = []
}

function toggleParticipant(nik) {
  const idx = selectedParticipantNiks.value.indexOf(nik)
  if (idx >= 0) {
    selectedParticipantNiks.value.splice(idx, 1)
  } else {
    if (!isOpenForAll.value && !form.value.is_unlimited && selectedParticipantNiks.value.length >= Number(form.value.max_quota || 25)) {
      feedback.value = {
        type: 'error',
        message: l(
          `Selected participants exceed student quota (${form.value.max_quota}). Increase quota first.`,
          `Jumlah peserta terpilih melebihi kuota murid (${form.value.max_quota}). Tambah kuota murid terlebih dahulu.`
        )
      }
      return
    }
    selectedParticipantNiks.value.push(nik)
  }
}

const selectedPicUsers = computed(() =>
  form.value.pic_user_ids
    .map(id => masterUsers.value.find(u => Number(u.id) === Number(id)))
    .filter(Boolean)
)

const filteredMasterUsers = computed(() => {
  const q = picSearch.value.trim().toLowerCase()
  if (!q) return masterUsers.value
  return masterUsers.value.filter(u =>
    u.name?.toLowerCase().includes(q) ||
    u.nik?.toLowerCase().includes(q) ||
    u.department?.toLowerCase().includes(q) ||
    u.email?.toLowerCase().includes(q) ||
    u.level?.level_name?.toLowerCase().includes(q)
  )
})

const filteredEditPicUsers = computed(() => {
  const q = picEditSearch.value.trim().toLowerCase()
  if (!q) return masterUsers.value
  return masterUsers.value.filter(u =>
    u.name?.toLowerCase().includes(q) ||
    u.nik?.toLowerCase().includes(q) ||
    u.department?.toLowerCase().includes(q) ||
    u.email?.toLowerCase().includes(q) ||
    u.level?.level_name?.toLowerCase().includes(q)
  )
})

function togglePicUser(userId) {
  const numId = Number(userId)
  const idx = form.value.pic_user_ids.findIndex(id => Number(id) === numId)
  if (idx >= 0) {
    form.value.pic_user_ids.splice(idx, 1)
  } else {
    form.value.pic_user_ids.push(numId)
  }
}

function toggleEditPicUser(userId) {
  const numId = Number(userId)
  const idx = picEditIds.value.findIndex(id => Number(id) === numId)
  if (idx >= 0) {
    picEditIds.value.splice(idx, 1)
  } else {
    picEditIds.value.push(numId)
  }
}

async function openEditPicModal(cls) {
  picEditTarget.value = cls
  const existingIds = Array.isArray(cls.pic_user_ids) && cls.pic_user_ids.length > 0
    ? cls.pic_user_ids.map(Number)
    : (Array.isArray(cls.pic_users) ? cls.pic_users.map(u => Number(u.id)) : [])
  picEditIds.value = Array.from(new Set(existingIds.filter(Boolean)))
  picEditSearch.value = ''
  showPicModal.value = true
  await ensureMasterUsersLoaded()
}

async function saveClassPics() {
  if (!picEditTarget.value) return
  const ok = await confirmAction({
    title: l('Update Person in Charge?', 'Perbarui Penanggung Jawab?'),
    message: l('Are you sure you want to save the selected Person in Charge?', 'Apakah Anda yakin ingin menyimpan daftar Penanggung Jawab ini?'),
    confirmText: l('Yes, Save', 'Ya, Simpan'),
    variant: 'primary'
  })
  if (!ok) return

  savingPic.value = true
  try {
    await apiClient.put(`/classes/${picEditTarget.value.id}`, {
      pic_user_ids: picEditIds.value
    })
    feedback.value = {
      type: 'success',
      message: l('Person in Charge updated successfully.', 'Penanggung Jawab berhasil diperbarui.')
    }
    showPicModal.value = false
    picEditTarget.value = null
    emit('refresh-program')
  } catch (err) {
    feedback.value = {
      type: 'error',
      message: err.response?.data?.message || l('Failed to update Person in Charge.', 'Gagal memperbarui Penanggung Jawab.')
    }
  } finally {
    savingPic.value = false
  }
}

async function submitNewClass() {
  if (!form.value.batch_name?.trim()) {
    feedback.value = { type: 'error', message: l('Batch / Class name is required.', 'Nama batch / kelas wajib diisi.') }
    return
  }
  const ok = await confirmAction({
    title: l('Save Class Batch?', 'Simpan Angkatan Kelas?'),
    message: l('Are you sure you want to save this class batch?', 'Apakah Anda yakin ingin menyimpan angkatan kelas ini?'),
    confirmText: l('Yes, Save', 'Ya, Simpan')
  })
  if (!ok) return
  if (!form.value.start_date || !form.value.end_date) {
    feedback.value = { type: 'error', message: l('Start date and end date are required.', 'Tanggal mulai dan selesai wajib diisi.') }
    return
  }
  if (!form.value.location_or_url?.trim()) {
    feedback.value = { type: 'error', message: l('Location or virtual URL is required.', 'Lokasi atau tautan kelas wajib diisi.') }
    return
  }
  const quota = (isOpenForAll.value || form.value.is_unlimited) ? null : parseInt(String(form.value.max_quota || 0), 10)
  if (!isOpenForAll.value && !form.value.is_unlimited && (!quota || quota < 1)) {
    feedback.value = { type: 'error', message: l('Student count / quota must be at least 1.', 'Jumlah murid / kuota minimal 1 orang.') }
    return
  }

  isSubmitting.value = true
  feedback.value = { type: '', message: '' }

  try {
    const enrolledParticipants = selectedParticipantNiks.value
      .map(nik => karyawans.value.find(k => k.nik === nik))
      .filter(Boolean)
      .map(k => ({
        nik: k.nik,
        name: k.nama,
        department: k.departemen,
        branch: k.kantor_cabang,
        position: k.jabatan,
        email: k.email
      }))

    const sessions = Array.isArray(props.program?.materials)
      ? props.program.materials.map((m, idx) => ({
          training_material_id: m.training_material_id || null,
          topic: m.material_name || m.material_code || `Sesi ${idx + 1}`,
          day: Math.max(1, parseInt(m.day ?? 1, 10) || 1),
          trainer_name: m.trainer_name || form.value.trainer_name || null
        }))
      : []

    const payload = {
      program_id: props.program.id,
      tna_proposal_id: props.program.tna_proposal_id || null,
      class_code: form.value.class_code?.trim() || null,
      batch_name: form.value.batch_name.trim(),
      method: form.value.method,
      start_date: form.value.start_date,
      end_date: form.value.end_date,
      daily_schedule: form.value.daily_schedule?.trim() || '08:30 - 16:30 WIB',
      duration_hours: Number(form.value.duration_hours || 8),
      duration_days: parseInt(String(form.value.duration_days || 1), 10) || 1,
      location_or_url: form.value.location_or_url.trim(),
      trainer_name: form.value.trainer_name?.trim() || null,
      pic_user_ids: form.value.pic_user_ids,
      max_quota: quota,
      is_unlimited: Boolean(isOpenForAll.value || form.value.is_unlimited),
      passing_grade: Number(form.value.passing_grade || 70),
      notes: form.value.notes?.trim() || null,
      sessions,
      enrolled_participants: enrolledParticipants
    }

    const { data } = await apiClient.post('/classes', payload)
    feedback.value = {
      type: 'success',
      message: data.message || l('Class batch created successfully.', 'Angkatan kelas baru berhasil dibuat.')
    }
    showCreateForm.value = false
    emit('refresh-program')
  } catch (err) {
    feedback.value = {
      type: 'error',
      message: err.response?.data?.message || l('Failed to create class batch.', 'Gagal membuat angkatan kelas.')
    }
  } finally {
    isSubmitting.value = false
  }
}

function formatScheduleRange(start, end) {
  if (!start) return '-'
  try {
    const s = new Date(start)
    if (isNaN(s.getTime())) return String(start).substring(0, 10)
    const months = locale.value === 'en'
      ? ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec']
      : ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des']

    const sd = String(s.getDate()).padStart(2, '0')
    if (!end || String(start).substring(0, 10) === String(end).substring(0, 10)) {
      return `${sd} ${months[s.getMonth()]} ${s.getFullYear()}`
    }
    const e = new Date(end)
    if (isNaN(e.getTime())) return `${String(start).substring(0, 10)} - ${String(end).substring(0, 10)}`
    const ed = String(e.getDate()).padStart(2, '0')
    if (s.getMonth() === e.getMonth() && s.getFullYear() === e.getFullYear()) {
      return `${sd} - ${ed} ${months[s.getMonth()]} ${s.getFullYear()}`
    }
    return `${sd} ${months[s.getMonth()]} - ${ed} ${months[e.getMonth()]} ${e.getFullYear()}`
  } catch {
    return `${start} - ${end}`
  }
}

onMounted(() => {
  buildDefaultBatchForm()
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
      <button type="button" @click="feedback = { type: '', message: '' }" class="hover:opacity-75 cursor-pointer">
        <X class="w-4 h-4" />
      </button>
    </div>

    <!-- Summary Header & Create Button -->
    <div class="bg-white rounded-3xl p-6 border border-gray-200/80 shadow-2xs space-y-4">
      <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div class="flex items-start gap-3">
          <div class="w-10 h-10 rounded-2xl bg-[#EBF4FC] text-[#0067AC] flex items-center justify-center shrink-0">
            <GraduationCap class="w-5 h-5" />
          </div>
          <div>
            <h3 class="text-sm font-bold text-gray-900 flex items-center gap-2 flex-wrap">
              <span>{{ $l('Program Classes & Student Quotas', 'Daftar Kelas & Jumlah Murid Program') }}</span>
              <span
                class="px-2 py-0.5 rounded-full text-[10px] font-bold border"
                :class="isOpenForAll ? 'bg-indigo-50 text-indigo-700 border-indigo-200' : 'bg-blue-50 text-[#0067AC] border-blue-200'"
              >
                {{ isOpenForAll ? 'Open for All' : 'Batch' }}
              </span>
            </h3>
            <p class="text-xs text-gray-500 mt-0.5">
              {{ isOpenForAll
                ? $l(
                  'Open for All programs automatically maintain 1 single class with unlimited participant capacity. Use Detail to enroll employees (Select All or individual).',
                  'Program Open for All otomatis memiliki 1 kelas tunggal dengan kuota tanpa batas (Unlimited). Buka Detail untuk mendaftarkan peserta (Select All atau pilih individu).'
                )
                : $l(
                  'Create multiple class batches directly from this program and configure student capacity (quota). The Class module is reserved for batch detailing.',
                  'Buat beberapa angkatan kelas (multiple class) langsung dari program ini beserta jumlah muridnya. Modul Class hanya digunakan untuk detailing kelas.'
                )
              }}
            </p>
            <div class="flex flex-wrap items-center gap-3 mt-2 text-[11px] font-bold">
              <span class="px-2.5 py-0.5 rounded-full bg-blue-50 text-[#0067AC] border border-blue-200 font-mono">
                {{ classes.length }} {{ $l('Classes', 'Kelas') }}
              </span>
              <span class="px-2.5 py-0.5 rounded-full bg-emerald-50 text-emerald-700 border border-emerald-200 font-mono">
                <template v-if="isOpenForAll">
                  {{ $l('Enrolled:', 'Terdaftar:') }} {{ totalEnrolled }} • {{ $l('Quota: Unlimited', 'Kuota: Tanpa Batas (Unlimited)') }}
                </template>
                <template v-else>
                  {{ $l('Total Capacity:', 'Total Kuota Murid:') }} {{ totalEnrolled }} / {{ totalQuota }} {{ $l('Students', 'Murid') }}
                </template>
              </span>
            </div>
          </div>
        </div>

        <button
          v-if="!isOpenForAll || classes.length === 0"
          type="button"
          @click="showCreateForm ? (showCreateForm = false) : openCreatePanel()"
          class="px-4 py-2.5 rounded-full bg-[#0067AC] hover:bg-[#00528c] text-white text-xs font-bold flex items-center gap-1.5 shadow-xs transition cursor-pointer shrink-0 self-start sm:self-center"
        >
          <Plus v-if="!showCreateForm" class="w-4 h-4" />
          <X v-else class="w-4 h-4" />
          <span>{{ showCreateForm ? $l('Close Form', 'Tutup Form') : (isOpenForAll ? $l('Create Single Class', 'Buat Kelas Tunggal') : $l('Create Class Batch', 'Buat Class Baru')) }}</span>
        </button>
        <span
          v-else
          class="px-3.5 py-2 rounded-full bg-indigo-50 text-indigo-800 border border-indigo-200 text-xs font-bold shrink-0 self-start sm:self-center"
        >
          {{ $l('Auto 1 Class (Open for All)', 'Otomatis 1 Kelas (Open for All)') }}
        </span>
      </div>

      <!-- Picked Target Jabatan & Competencies from Tab 1 -->
      <div class="grid grid-cols-1 lg:grid-cols-2 gap-4 pt-4 border-t border-gray-100 text-xs">
        <div class="p-3.5 rounded-2xl bg-[#F8FAFC] border border-gray-200/70 space-y-2">
          <div class="flex items-center justify-between">
            <span class="text-[11px] font-extrabold uppercase tracking-wider text-gray-700 flex items-center gap-1.5">
              <Briefcase class="w-3.5 h-3.5 text-[#0067AC]" />
              <span>{{ $l('Selected Target Job Positions', 'Sasaran Jabatan Terpilih') }}</span>
            </span>
            <span class="text-[10px] font-mono font-bold text-gray-500">{{ targetPositions.length }}</span>
          </div>
          <div v-if="targetPositions.length > 0" class="flex flex-wrap gap-1.5">
            <span
              v-for="pos in targetPositions"
              :key="pos"
              class="px-2.5 py-1 rounded-full bg-[#EBF4FC] text-[#002855] border border-blue-200 text-[11px] font-bold"
            >
              {{ pos }}
            </span>
          </div>
          <p v-else class="text-[11px] text-gray-400 italic">
            {{ $l('No target job positions specified on Program info tab.', 'Belum ada sasaran jabatan dipilih pada tab informasi program.') }}
          </p>
        </div>

        <div class="p-3.5 rounded-2xl bg-[#F8FAFC] border border-gray-200/70 space-y-2">
          <div class="flex items-center justify-between">
            <span class="text-[11px] font-extrabold uppercase tracking-wider text-gray-700 flex items-center gap-1.5">
              <Award class="w-3.5 h-3.5 text-[#0067AC]" />
              <span>{{ $l('Selected Target Competencies', 'Kompetensi Target Terpilih') }}</span>
            </span>
            <span class="text-[10px] font-mono font-bold text-gray-500">{{ targetCompetencies.length }}</span>
          </div>
          <div v-if="targetCompetencies.length > 0" class="flex flex-wrap gap-1.5">
            <span
              v-for="(comp, idx) in targetCompetencies"
              :key="comp.id || comp.code || idx"
              class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full bg-white border border-gray-200 text-[11px] font-bold text-gray-800"
            >
              <span v-if="comp.code" class="font-mono text-[#0067AC]">{{ comp.code }}</span>
              <span class="truncate max-w-[160px]">{{ comp.name }}</span>
              <span class="px-1.5 py-0.5 rounded-full text-[9px] border" :class="competencyLevelBadgeClass(comp.level)">
                Lv.{{ comp.level }}
              </span>
            </span>
          </div>
          <p v-else class="text-[11px] text-gray-400 italic">
            {{ $l('No competencies selected on Program info tab.', 'Belum ada kompetensi dipilih pada tab informasi program.') }}
          </p>
        </div>
      </div>
    </div>

    <!-- Create Class Form Panel (Supports creating multiple batches sequentially) -->
    <div v-if="showCreateForm" class="bg-white rounded-3xl p-6 sm:p-7 border-2 border-[#0067AC]/25 shadow-sm space-y-5">
      <div class="flex items-center justify-between border-b border-gray-100 pb-3">
        <div class="flex items-center gap-2">
          <Calendar class="w-4 h-4 text-[#0067AC]" />
          <h4 class="text-sm font-extrabold text-gray-900">
            {{ $l(`New Class Batch for ${program.program_code}`, `Tambah Class Baru — ${program.program_code}`) }}
          </h4>
        </div>
        <span class="text-[11px] font-mono font-semibold text-gray-500">
          {{ $l('Batch #', 'Angkatan ke-') }}{{ classes.length + 1 }}
        </span>
      </div>

      <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4 text-xs">
        <div class="md:col-span-2">
          <label class="block font-bold text-gray-700 mb-1.5">{{ $l('Class / Batch Name', 'Nama Kelas / Angkatan') }} *</label>
          <input
            v-model="form.batch_name"
            type="text"
            class="w-full px-3.5 py-2.5 rounded-xl border border-gray-300 font-semibold text-gray-900 focus:border-[#0067AC] focus:outline-none"
            :placeholder="$l('e.g. Executive Cyber Security', 'mis. Executive Cyber Security & Cloud Defense')"
          />
        </div>

        <div>
          <label class="block font-bold text-gray-700 mb-1.5">{{ $l('Student Quota (Jumlah Murid)', 'Jumlah Murid / Kuota') }} *</label>
          <div
            v-if="isOpenForAll || form.is_unlimited"
            class="w-full px-3.5 py-2.5 rounded-xl border border-emerald-200 bg-emerald-50 font-bold text-emerald-700 text-xs"
          >
            {{ $l('Unlimited (Open for All)', 'Tanpa Batas / Unlimited (Open for All)') }}
          </div>
          <input
            v-else
            v-model.number="form.max_quota"
            type="number"
            min="1"
            max="5000"
            class="w-full px-3.5 py-2.5 rounded-xl border border-gray-300 font-mono font-extrabold text-[#0067AC] focus:border-[#0067AC] focus:outline-none"
          />
        </div>

        <div>
          <label class="block font-bold text-gray-700 mb-1.5">{{ $l('Class Code (Optional Auto)', 'Kode Kelas (Opsional Auto)') }}</label>
          <input
            v-model="form.class_code"
            type="text"
            class="w-full px-3.5 py-2.5 rounded-xl border border-gray-300 font-mono font-semibold text-gray-800 focus:border-[#0067AC] focus:outline-none"
            :placeholder="$l('Auto-generated if blank', 'Otomatis jika dikosongkan')"
          />
        </div>

        <div>
          <label class="block font-bold text-gray-700 mb-1.5">{{ $l('Delivery Method', 'Metode Pelaksanaan') }} *</label>
          <select
            v-model="form.method"
            class="w-full px-3.5 py-2.5 rounded-xl border border-gray-300 font-semibold text-gray-900 focus:border-[#0067AC] focus:outline-none"
          >
            <option v-for="m in methodOptions" :key="m.value" :value="m.value">{{ m.label }}</option>
          </select>
        </div>

        <div>
          <label class="block font-bold text-gray-700 mb-1.5">{{ $l('Daily Schedule', 'Jam Pelaksanaan') }}</label>
          <input
            v-model="form.daily_schedule"
            type="text"
            class="w-full px-3.5 py-2.5 rounded-xl border border-gray-300 font-mono font-semibold text-gray-800 focus:border-[#0067AC] focus:outline-none"
          />
        </div>

        <div>
          <label class="block font-bold text-gray-700 mb-1.5">{{ $l('Start Date', 'Tanggal Mulai') }} *</label>
          <input
            v-model="form.start_date"
            @change="onBatchDatesChange"
            type="date"
            class="w-full px-3.5 py-2.5 rounded-xl border border-gray-300 font-semibold text-gray-900 focus:border-[#0067AC] focus:outline-none"
          />
        </div>

        <div>
          <label class="block font-bold text-gray-700 mb-1.5">{{ $l('End Date', 'Tanggal Selesai') }} *</label>
          <input
            v-model="form.end_date"
            @change="onBatchDatesChange"
            type="date"
            class="w-full px-3.5 py-2.5 rounded-xl border border-gray-300 font-semibold text-gray-900 focus:border-[#0067AC] focus:outline-none"
          />
        </div>

        <div>
          <label class="block font-bold text-gray-700 mb-1.5">{{ $l('Passing Grade', 'Nilai Kelulusan Minimal') }}</label>
          <input
            v-model.number="form.passing_grade"
            type="number"
            min="0"
            max="100"
            class="w-full px-3.5 py-2.5 rounded-xl border border-gray-300 font-mono font-bold text-gray-900 focus:border-[#0067AC] focus:outline-none"
          />
        </div>

        <div>
          <label class="block font-bold text-gray-700 mb-1.5">{{ $l('Duration (Hours)', 'Durasi (Jam)') }} *</label>
          <div class="relative">
            <input
              v-model.number="form.duration_hours"
              type="number"
              min="0.5"
              max="1000"
              step="0.5"
              class="w-full pl-3.5 pr-16 py-2.5 rounded-xl border border-gray-300 font-mono font-bold text-[#0067AC] focus:border-[#0067AC] focus:outline-none"
            />
            <span class="absolute right-3 top-1/2 -translate-y-1/2 text-[11px] font-bold text-gray-400 pointer-events-none">{{ $l('Hours', 'Jam') }}</span>
          </div>
        </div>

        <div>
          <label class="block font-bold text-gray-700 mb-1.5">{{ $l('Total Days', 'Jumlah Hari (Day)') }} *</label>
          <div class="relative">
            <input
              v-model.number="form.duration_days"
              type="number"
              min="1"
              max="365"
              step="1"
              class="w-full pl-3.5 pr-14 py-2.5 rounded-xl border border-gray-300 font-mono font-bold text-gray-900 focus:border-[#0067AC] focus:outline-none"
            />
            <span class="absolute right-3 top-1/2 -translate-y-1/2 text-[11px] font-bold text-gray-400 pointer-events-none">{{ $l('Days', 'Hari') }}</span>
          </div>
        </div>

        <div class="md:col-span-2">
          <label class="block font-bold text-gray-700 mb-1.5">{{ $l('Room / Location / Meeting URL', 'Ruangan / Lokasi / Tautan Virtual') }} *</label>
          <input
            v-model="form.location_or_url"
            list="program-class-locations"
            type="text"
            class="w-full px-3.5 py-2.5 rounded-xl border border-gray-300 font-semibold text-gray-900 focus:border-[#0067AC] focus:outline-none"
          />
          <datalist id="program-class-locations">
            <option v-for="loc in masterLocations" :key="loc.id" :value="loc.name" />
          </datalist>
        </div>

        <div>
          <label class="block font-bold text-gray-700 mb-1.5">{{ $l('Facilitator / Instructor', 'Fasilitator / Pengajar') }}</label>
          <input
            v-model="form.trainer_name"
            list="program-class-facilitators"
            type="text"
            class="w-full px-3.5 py-2.5 rounded-xl border border-gray-300 font-semibold text-gray-900 focus:border-[#0067AC] focus:outline-none"
          />
          <datalist id="program-class-facilitators">
            <option v-for="fac in masterFacilitators" :key="fac.id" :value="fac.name" />
          </datalist>
        </div>

        <!-- Class PIC (Multiple from Master Pengguna) -->
        <div class="md:col-span-3 bg-[#F8FAFC] p-4 rounded-2xl border border-gray-200 space-y-3">
          <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
            <div>
              <label class="text-xs font-bold text-gray-800 flex items-center gap-1.5">
                <UserCheck class="w-3.5 h-3.5 text-[#0067AC]" />
                <span>{{ $l('Person in Charge (Linked to User Master)', 'Penanggung Jawab (Terhubung ke Master Pengguna)') }}</span>
              </label>
              <p class="text-[11px] text-gray-500">
                {{ $l('Select one or more users responsible as Person in Charge for this class.', 'Pilih satu atau lebih pengguna sebagai Penanggung Jawab untuk kelas ini.') }}
              </p>
            </div>
            <span class="px-2.5 py-1 rounded-full bg-[#EBF4FC] text-[#0067AC] text-[11px] font-bold self-start sm:self-auto">
              {{ form.pic_user_ids.length }} {{ $l('Person in Charge Selected', 'Penanggung Jawab Terpilih') }}
            </span>
          </div>

          <div v-if="selectedPicUsers.length > 0" class="flex flex-wrap gap-1.5">
            <span
              v-for="u in selectedPicUsers"
              :key="u.id"
              class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full bg-white border border-[#0067AC]/30 text-[#002855] text-[11px] font-bold shadow-2xs"
            >
              <span>{{ u.name }}</span>
              <span v-if="u.nik" class="font-mono text-[10px] text-gray-400">({{ u.nik }})</span>
              <button
                type="button"
                @click="togglePicUser(u.id)"
                class="text-gray-400 hover:text-rose-600 cursor-pointer"
                :title="$l('Remove Person in Charge', 'Hapus Penanggung Jawab')"
              >
                <X class="w-3 h-3" />
              </button>
            </span>
          </div>

          <div class="relative">
            <Search class="w-3.5 h-3.5 text-gray-400 absolute left-3 top-1/2 -translate-y-1/2" />
            <input
              v-model="picSearch"
              type="text"
              :placeholder="$l('Search user name, NIK, department, or role...', 'Cari nama pengguna, NIK, departemen, atau role...')"
              class="w-full pl-9 pr-3.5 py-2 rounded-xl border border-gray-300 bg-white text-xs font-medium text-gray-800 focus:border-[#0067AC] focus:outline-none"
            />
          </div>

          <div v-if="loadingUsers" class="py-4 text-center text-xs text-gray-400">
            {{ $l('Loading Master Pengguna...', 'Memuat data Master Pengguna...') }}
          </div>
          <div v-else-if="filteredMasterUsers.length === 0" class="py-3 text-center text-xs text-gray-400">
            {{ $l('No matching users found in Master Pengguna.', 'Tidak ada pengguna yang sesuai di Master Pengguna.') }}
          </div>
          <div v-else class="max-h-40 overflow-y-auto grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-2 pr-1">
            <button
              v-for="u in filteredMasterUsers"
              :key="u.id"
              type="button"
              @click="togglePicUser(u.id)"
              class="p-2.5 rounded-xl border text-left transition flex items-start justify-between gap-2 cursor-pointer"
              :class="form.pic_user_ids.includes(Number(u.id)) ? 'bg-[#EBF4FC] border-[#0067AC] text-[#002855]' : 'bg-white border-gray-200 hover:border-gray-300'"
            >
              <div class="min-w-0">
                <p class="font-bold text-gray-900 truncate">{{ u.name }}</p>
                <p class="text-[10px] text-gray-500 truncate">
                  {{ u.nik || '-' }} • {{ u.department || u.level?.level_name || 'User' }}
                </p>
              </div>
              <CheckCircle2 v-if="form.pic_user_ids.includes(Number(u.id))" class="w-4 h-4 text-[#0067AC] shrink-0 mt-0.5" />
            </button>
          </div>
        </div>
      </div>

      <!-- Optional Initial Student / Employee Enrollment -->
      <div class="bg-[#F8FAFC] p-4 rounded-2xl border border-gray-200 space-y-3">
        <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-2.5">
          <div>
            <p class="text-xs font-bold text-gray-800 flex items-center gap-1.5">
              <Users class="w-3.5 h-3.5 text-[#0067AC]" />
              <span>{{ $l('Enroll Students Now (Optional)', 'Masukkan Daftar Murid Awal (Opsional)') }}</span>
            </p>
            <p class="text-[11px] text-gray-500">
              {{ (isOpenForAll || form.is_unlimited)
                ? $l(
                  `Selected ${selectedParticipantNiks.length} participants (Unlimited quota). You can also enroll/adjust later in Class Detail.`,
                  `Terpilih ${selectedParticipantNiks.length} peserta (Kuota Tanpa Batas). Peserta juga bisa dikelola nanti di detail kelas.`
                )
                : $l(
                  `Selected ${selectedParticipantNiks.length} of ${form.max_quota} quota. You can also enroll/adjust students later in the Class Detail module.`,
                  `Terpilih ${selectedParticipantNiks.length} dari kuota ${form.max_quota} murid. Peserta juga bisa dikelola nanti di detailing modul Class.`
                )
              }}
            </p>
          </div>

          <div class="flex flex-wrap items-center gap-2">
            <button
              type="button"
              @click="selectAllKaryawan"
              :disabled="filteredKaryawans.length === 0"
              class="px-2.5 py-1.5 rounded-xl bg-white border border-gray-300 hover:border-[#0067AC] hover:text-[#0067AC] text-[11px] font-bold text-gray-700 transition flex items-center gap-1 cursor-pointer disabled:opacity-40"
            >
              <CheckSquare class="w-3.5 h-3.5 text-[#0067AC]" />
              <span>{{ $l(`Select All (${filteredKaryawans.length})`, `Select All Karyawan (${filteredKaryawans.length})`) }}</span>
            </button>

            <button
              type="button"
              @click="selectAllByTargetJabatan"
              :disabled="matchingTargetKaryawans.length === 0"
              class="px-2.5 py-1.5 rounded-xl bg-[#EBF4FC] border border-blue-200 hover:bg-[#d5e9f8] text-[11px] font-bold text-[#0067AC] transition flex items-center gap-1 cursor-pointer disabled:opacity-40"
              :title="$l('Select all employees whose position matches Tab 1 target positions', 'Pilih semua karyawan sesuai jabatan target pada tab depan')"
            >
              <Briefcase class="w-3.5 h-3.5" />
              <span>{{ $l(`Select by Jabatan (${matchingTargetKaryawans.length})`, `Select All by Jabatan (${matchingTargetKaryawans.length})`) }}</span>
            </button>

            <button
              v-if="selectedParticipantNiks.length > 0"
              type="button"
              @click="clearSelectedParticipants"
              class="px-2.5 py-1.5 rounded-xl bg-rose-50 border border-rose-200 hover:bg-rose-100 text-[11px] font-bold text-rose-700 transition cursor-pointer"
            >
              {{ $l('Clear', 'Kosongkan') }}
            </button>

            <div class="relative w-full sm:w-56">
              <Search class="w-3.5 h-3.5 text-gray-400 absolute left-3 top-1/2 -translate-y-1/2" />
              <input
                v-model="studentSearch"
                type="text"
                :placeholder="$l('Search name, NIK, position...', 'Cari nama, NIK, jabatan...')"
                class="w-full pl-8 pr-3 py-1.5 rounded-xl bg-white border border-gray-300 text-xs focus:border-[#0067AC] focus:outline-none"
              />
            </div>
          </div>
        </div>

        <div v-if="loadingKaryawan" class="text-[11px] text-gray-500 py-2">
          {{ $l('Loading employee master list...', 'Memuat daftar pegawai...') }}
        </div>
        <div v-else class="max-h-52 overflow-y-auto grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-2">
          <button
            v-for="emp in filteredKaryawans"
            :key="emp.nik"
            type="button"
            @click="toggleParticipant(emp.nik)"
            class="text-left px-3 py-2 rounded-xl border text-[11px] transition flex items-start justify-between gap-2 cursor-pointer"
            :class="selectedParticipantNiks.includes(emp.nik) ? 'bg-[#EBF4FC] border-[#0067AC] text-[#002855]' : 'bg-white border-gray-200 text-gray-700 hover:border-blue-200'"
          >
            <div class="min-w-0">
              <div class="flex items-center gap-1.5">
                <p class="font-bold truncate">{{ emp.nama }}</p>
                <span
                  v-if="targetPositions.includes(emp.jabatan)"
                  class="px-1.5 py-0.2 rounded-full bg-emerald-50 text-emerald-700 border border-emerald-200 text-[9px] font-bold shrink-0"
                >
                  {{ $l('Match', 'Sesuai') }}
                </span>
              </div>
              <p class="text-[10px] text-gray-500 truncate">{{ emp.nik }} • {{ emp.jabatan }}</p>
            </div>
            <CheckCircle2 v-if="selectedParticipantNiks.includes(emp.nik)" class="w-4 h-4 text-[#0067AC] shrink-0 mt-0.5" />
          </button>
        </div>
      </div>

      <div class="flex items-center justify-end gap-2.5 pt-2 border-t border-gray-100">
        <button
          type="button"
          @click="showCreateForm = false"
          class="px-4 py-2 rounded-xl border border-gray-300 text-xs font-bold text-gray-600 hover:bg-gray-100 cursor-pointer"
        >
          {{ $l('Cancel', 'Batal') }}
        </button>
        <button
          type="button"
          :disabled="isSubmitting"
          @click="submitNewClass"
          class="px-5 py-2.5 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold flex items-center gap-1.5 shadow-sm disabled:opacity-50 cursor-pointer"
        >
          <Save class="w-4 h-4" />
          <span>{{ isSubmitting ? $l('Creating Class...', 'Menyimpan Class...') : $l('Save Class Batch', 'Simpan Class Baru') }}</span>
        </button>
      </div>
    </div>

    <!-- Existing Classes Table -->
    <div class="bg-white rounded-3xl border border-gray-200/80 shadow-2xs overflow-hidden">
      <div class="overflow-x-auto">
        <table class="w-full text-xs text-left border-collapse">
          <thead class="bg-[#F8FAFC] text-gray-700 font-bold border-b border-gray-200">
            <tr>
              <th class="py-3 px-4 w-12 text-center">No</th>
              <th class="py-3 px-4 min-w-[220px]">{{ $l('Class Code & Batch Name', 'Kode & Nama Angkatan') }}</th>
              <th class="py-3 px-4 min-w-[160px] whitespace-nowrap">{{ $l('Schedule', 'Jadwal') }}</th>
              <th class="py-3 px-4 min-w-[190px]">{{ $l('Method & Location', 'Metode & Lokasi') }}</th>
              <th class="py-3 px-4 min-w-[160px]">{{ $l('Instructor', 'Pengajar') }}</th>
              <th class="py-3 px-4 min-w-[220px]">{{ $l('Person in Charge', 'Penanggung Jawab') }}</th>
              <th class="py-3 px-4 w-36 text-center whitespace-nowrap">{{ $l('Students / Quota', 'Jumlah Murid / Kuota') }}</th>
              <th class="py-3 px-4 w-32 text-center">{{ $l('Status', 'Status') }}</th>
              <th class="py-3 px-4 w-28 text-center">{{ $l('Detail', 'Detailing') }}</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-gray-100">
            <tr v-if="classes.length === 0">
              <td colspan="9" class="py-10 text-center text-gray-400 font-medium">
                {{ $l('No class batches have been created for this program yet. Click "Create Class Batch" above.', 'Belum ada kelas untuk program ini. Klik tombol "Buat Class Baru" di atas.') }}
              </td>
            </tr>
            <tr v-for="(cls, idx) in classes" :key="cls.id" class="hover:bg-blue-50/20 transition">
              <td class="py-3.5 px-4 text-center font-mono font-bold text-gray-400">{{ idx + 1 }}</td>
              <td class="py-3.5 px-4">
                <div class="max-w-[240px]">
                  <p class="font-bold text-gray-900 truncate">{{ cls.batch_name }}</p>
                  <p class="font-mono text-[11px] font-semibold text-[#0067AC] mt-0.5 truncate">{{ cls.class_code }}</p>
                </div>
              </td>
              <td class="py-3.5 px-4 whitespace-nowrap">
                <p class="font-bold text-gray-900">{{ formatScheduleRange(cls.start_date, cls.end_date) }}</p>
                <p class="text-[11px] text-gray-500 font-mono flex items-center gap-1 mt-0.5">
                  <Clock class="w-3 h-3 text-gray-400" />
                  <span>{{ cls.daily_schedule || '08:30 - 16:30 WIB' }}</span>
                </p>
                <p v-if="cls.duration_days || cls.duration_hours" class="text-[10px] font-bold text-[#0067AC] font-mono mt-0.5">
                  {{ cls.duration_days || 1 }} {{ $l('Days', 'Hari') }} • {{ cls.duration_hours || 8 }} {{ $l('Hours', 'Jam') }}
                </p>
              </td>
              <td class="py-3.5 px-4">
                <span class="inline-block text-[10px] font-bold px-2 py-0.5 rounded-full bg-blue-50 text-[#0067AC] border border-blue-100 mb-1">
                  {{ cls.method || 'In-Classroom' }}
                </span>
                <p class="text-[11px] text-gray-600 flex items-center gap-1 max-w-[200px]">
                  <MapPin class="w-3 h-3 text-gray-400 shrink-0" />
                  <span class="truncate">{{ cls.location_or_url || '-' }}</span>
                </p>
              </td>
              <td class="py-3.5 px-4 font-semibold text-gray-800">
                <span class="block truncate max-w-[180px]">{{ cls.trainer_name || '-' }}</span>
              </td>
              <td class="py-3.5 px-4">
                <div class="flex items-start justify-between gap-2">
                  <div class="flex flex-col items-start gap-1 min-w-0">
                    <template v-if="Array.isArray(cls.pic_users) && cls.pic_users.length > 0">
                      <span
                        v-for="pic in cls.pic_users"
                        :key="pic.id"
                        class="inline-flex items-center px-2.5 py-0.5 rounded-lg text-[11px] font-semibold bg-[#EBF4FC] text-[#0067AC] border border-blue-200/70 whitespace-nowrap"
                      >
                        {{ pic.name }}
                      </span>
                    </template>
                    <span
                      v-else-if="cls.pic_name"
                      class="inline-flex items-center px-2.5 py-0.5 rounded-lg text-[11px] font-semibold bg-gray-100 text-gray-700 border border-gray-200/80 whitespace-nowrap"
                    >
                      {{ cls.pic_name }}
                    </span>
                    <span v-else class="text-[11px] text-gray-400">-</span>
                  </div>
                  <button
                    type="button"
                    @click="openEditPicModal(cls)"
                    class="p-1.5 rounded-lg text-gray-400 hover:text-[#0067AC] hover:bg-blue-50 transition cursor-pointer shrink-0"
                    :title="$l('Edit Person in Charge', 'Atur Penanggung Jawab')"
                  >
                    <Edit2 class="w-3.5 h-3.5" />
                  </button>
                </div>
              </td>
              <td class="py-3.5 px-4 text-center whitespace-nowrap">
                <span class="font-mono font-bold text-[#0067AC]">{{ cls.enrollments_count ?? cls.enrolled_count ?? 0 }}</span>
                <span v-if="cls.is_unlimited || isOpenForAll" class="text-emerald-600 font-bold"> / {{ $l('Unlimited', 'Tanpa Batas') }}</span>
                <span v-else class="text-gray-400 font-mono"> / {{ cls.max_quota || 25 }}</span>
                <span class="block text-[10px] text-gray-500 font-medium">{{ $l('Students', 'Murid') }}</span>
              </td>
              <td class="py-3.5 px-4 text-center whitespace-nowrap">
                <span
                  class="inline-flex items-center px-2.5 py-0.5 rounded-full text-[10px] font-bold border"
                  :class="cls.dual_control_status === 'APPROVED' ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : 'bg-amber-50 text-amber-700 border-amber-200'"
                >
                  {{ cls.dual_control_status === 'APPROVED' ? $l('Approved', 'Disetujui') : $l('Pending Checker', 'Menunggu Checker') }}
                </span>
              </td>
              <td class="py-3.5 px-4 text-center">
                <button
                  type="button"
                  @click="emit('open-class-detail', cls.id)"
                  class="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-xl bg-[#EBF4FC] hover:bg-[#d5e9f8] text-[#0067AC] font-bold text-[11px] transition cursor-pointer"
                  :title="$l('Open Class Detail in Class Module', 'Buka Detailing Kelas di Modul Class')"
                >
                  <Eye class="w-3.5 h-3.5" />
                  <span>{{ $l('Detail', 'Detail') }}</span>
                </button>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <!-- Edit Class PIC Modal -->
    <div v-if="showPicModal" class="fixed inset-0 z-50 bg-black/40 backdrop-blur-xs flex items-center justify-center p-4">
      <div class="bg-white rounded-3xl border border-gray-100 shadow-2xl max-w-xl w-full p-6 space-y-4 text-xs">
        <div class="flex items-center justify-between pb-3 border-b border-gray-100">
          <div class="flex items-center gap-2.5">
            <div class="w-9 h-9 rounded-2xl bg-[#EBF4FC] text-[#0067AC] flex items-center justify-center">
              <UserCheck class="w-4 h-4" />
            </div>
            <div>
              <h3 class="text-sm font-extrabold text-[#002855]">
                {{ $l('Manage Person in Charge', 'Atur Penanggung Jawab') }}
              </h3>
              <p class="text-[11px] text-gray-500">
                {{ picEditTarget?.batch_name }} ({{ picEditIds.length }} {{ $l('selected', 'terpilih') }})
              </p>
            </div>
          </div>
          <button type="button" @click="showPicModal = false" class="p-1 text-gray-400 hover:text-gray-600 cursor-pointer">
            <X class="w-4 h-4" />
          </button>
        </div>

        <div class="relative">
          <Search class="w-3.5 h-3.5 text-gray-400 absolute left-3 top-1/2 -translate-y-1/2" />
          <input
            v-model="picEditSearch"
            type="text"
            :placeholder="$l('Search user name, NIK, department, or role...', 'Cari nama pengguna, NIK, departemen, atau role...')"
            class="w-full pl-9 pr-3.5 py-2 rounded-xl border border-gray-300 bg-white text-xs font-medium text-gray-800 focus:border-[#0067AC] focus:outline-none"
          />
        </div>

        <div v-if="loadingUsers" class="py-6 text-center text-gray-400">
          {{ $l('Loading Master Pengguna...', 'Memuat data Master Pengguna...') }}
        </div>
        <div v-else-if="filteredEditPicUsers.length === 0" class="py-6 text-center text-gray-400">
          {{ $l('No matching users found.', 'Tidak ada pengguna yang sesuai.') }}
        </div>
        <div v-else class="max-h-64 overflow-y-auto grid grid-cols-1 sm:grid-cols-2 gap-2 pr-1">
          <button
            v-for="u in filteredEditPicUsers"
            :key="u.id"
            type="button"
            @click="toggleEditPicUser(u.id)"
            class="p-2.5 rounded-xl border text-left transition flex items-start justify-between gap-2 cursor-pointer"
            :class="picEditIds.includes(Number(u.id)) ? 'bg-[#EBF4FC] border-[#0067AC] text-[#002855]' : 'bg-white border-gray-200 hover:border-gray-300'"
          >
            <div class="min-w-0">
              <p class="font-bold text-gray-900 truncate">{{ u.name }}</p>
              <p class="text-[10px] text-gray-500 truncate">
                {{ u.nik || '-' }} • {{ u.department || u.level?.level_name || 'User' }}
              </p>
            </div>
            <CheckCircle2 v-if="picEditIds.includes(Number(u.id))" class="w-4 h-4 text-[#0067AC] shrink-0 mt-0.5" />
          </button>
        </div>

        <div class="flex justify-end gap-2 pt-3 border-t border-gray-100">
          <button
            type="button"
            @click="showPicModal = false"
            class="px-4 py-2 rounded-xl border border-gray-200 text-gray-600 font-bold hover:bg-gray-50 cursor-pointer"
          >
            {{ $l('Cancel', 'Batal') }}
          </button>
          <button
            type="button"
            :disabled="savingPic"
            @click="saveClassPics"
            class="px-5 py-2 rounded-xl bg-[#0067AC] hover:bg-[#00558F] text-white font-bold flex items-center gap-1.5 cursor-pointer disabled:opacity-50"
          >
            <Save class="w-3.5 h-3.5" />
            <span>{{ savingPic ? $l('Saving...', 'Menyimpan...') : $l('Save Person in Charge', 'Simpan Penanggung Jawab') }}</span>
          </button>
        </div>
      </div>
    </div>
  </div>
</template>
