<script setup>
import { ref, computed, onMounted, watch, defineAsyncComponent } from 'vue'
import * as XLSX from 'xlsx'
import { useAuthStore } from '@/stores/auth'
import apiClient from '@/api/client'
import { useI18n } from '@/i18n'
import { useConfirm } from '@/composables/useConfirm'
import EmployeeFormPage from '@/components/modules/rbac/EmployeeFormPage.vue'
const AuditTrailPanel = defineAsyncComponent(() => import('@/components/AuditTrailPanel.vue'))
import {
  Users,
  ShieldCheck,
  KeyRound,
  UserPlus,
  Edit2,
  Trash2,
  CheckCircle2,
  AlertCircle,
  Search,
  Filter,
  Check,
  X,
  Crown,
  Lock,
  Building,
  Briefcase,
  Phone,
  Mail,
  UserCheck,
  RefreshCw,
  ChevronRight,
  Sliders,
  Save,
  CheckSquare,
  Square,
  BadgeCheck,
  Calendar,
  Award,
  Clock,
  Sparkles,
  Plus,
  Smartphone,
  Upload,
  Download,
  FileSpreadsheet,
  AlertTriangle
} from 'lucide-vue-next'

const { l } = useI18n()
const { confirmAction } = useConfirm()
const auth = useAuthStore()

const props = defineProps({
  subTab: {
    type: String,
    default: 'users'
  }
})

const emit = defineEmits(['open-modal', 'update:subTab'])

// Tab State synced with parent
const internalSubTab = ref('users')
const activeSubTab = computed({
  get: () => props.subTab || internalSubTab.value,
  set: (val) => {
    internalSubTab.value = val
    emit('update:subTab', val)
  }
})

// Data State
const loading = ref(true)
const savingMatrix = ref(false)
const savingUser = ref(false)
const feedbackMsg = ref('')
const feedbackType = ref('success') // 'success' | 'error'

const users = ref([])
const levels = ref([])
const karyawans = ref([])
const permissionModules = ref([])

const stats = ref({
  total_users: 0,
  active_users: 0,
  total_levels: 0,
  total_permissions: 0
})

// Search & Filter State (Users)
const searchQuery = ref('')
const selectedRoleFilter = ref('ALL')

// Form Modal State (User)
const showUserModal = ref(false)
const editingUser = ref(null)
const userForm = ref({
  name: '',
  username: '',
  email: '',
  password: '',
  level_id: null,
  karyawan_id: '',
  department: '',
  branch: 'Kantor Pusat Sudirman',
  phone: '',
  is_active: true,
  can_access_employee_portal: true,
  can_access_superapp: false
})

// Delete User Modal State
const showDeleteUserModal = ref(false)
const userToDelete = ref(null)
const deletingUser = ref(false)

// Master Karyawan State
const karyawanList = ref([])
const loadingKaryawan = ref(false)
const searchKaryawan = ref('')
const filterStKerja = ref('ALL')
const filterCabang = ref('ALL')

const karyawanStats = ref({
  total_karyawan: 0,
  aktif_karyawan: 0,
  total_cabang: 0,
  target_jam_avg: 20
})

const karyawanViewMode = ref('list') // 'list' | 'create' | 'edit'
const editingKaryawan = ref(null)

const showDeleteKaryawanModal = ref(false)
const karyawanToDelete = ref(null)
const deletingKaryawan = ref(false)

// RBAC Role / Rules Create & Edit Modal State
const showLevelModal = ref(false)
const editingLevel = ref(null)
const savingLevel = ref(false)
const levelForm = ref({
  level: '',
  role: '',
  keterangan: '',
  is_admin: false,
  controller_keys: []
})

// RBAC Matrix State
const selectedLevelId = ref(1)
const activePermissionKeys = ref(new Set())

const selectedLevel = computed(() => {
  return levels.value.find(l => l.level_id === selectedLevelId.value)
})

// Computed Filtered Users
const filteredUsers = computed(() => {
  let list = users.value
  if (selectedRoleFilter.value !== 'ALL') {
    list = list.filter(u => u.level_id === Number(selectedRoleFilter.value))
  }
  if (searchQuery.value.trim()) {
    const q = searchQuery.value.toLowerCase()
    list = list.filter(u =>
      u.name?.toLowerCase().includes(q) ||
      u.email?.toLowerCase().includes(q) ||
      u.nik?.toLowerCase().includes(q) ||
      u.department?.toLowerCase().includes(q) ||
      u.karyawan?.nama?.toLowerCase().includes(q)
    )
  }
  return list
})

// Computed Filtered Karyawans
const filteredKaryawans = computed(() => {
  let list = karyawanList.value
  if (filterStKerja.value !== 'ALL') {
    list = list.filter(k => k.st_kerja === filterStKerja.value)
  }
  if (filterCabang.value !== 'ALL') {
    list = list.filter(k => (k.unit || k.kantor_cabang) === filterCabang.value)
  }
  if (searchKaryawan.value.trim()) {
    const q = searchKaryawan.value.toLowerCase()
    list = list.filter(k =>
      k.nama?.toLowerCase().includes(q) ||
      k.nik?.toLowerCase().includes(q) ||
      k.email?.toLowerCase().includes(q) ||
      k.departemen?.toLowerCase().includes(q) ||
      k.direktorat?.toLowerCase().includes(q) ||
      k.unit?.toLowerCase().includes(q) ||
      k.jabatan?.toLowerCase().includes(q) ||
      k.kantor_cabang?.toLowerCase().includes(q)
    )
  }
  return list
})

const uniqueCabangList = computed(() => {
  const set = new Set(karyawanList.value.map(k => k.unit || k.kantor_cabang).filter(Boolean))
  return Array.from(set)
})

const roleFilterOptions = computed(() => [
  { value: 'ALL', label: l(`All Roles (${levels.value.length})`, `Semua Peran (${levels.value.length})`) },
  ...levels.value.map(lvl => ({
    value: lvl.level_id,
    label: lvl.level,
    subLabel: lvl.keterangan || lvl.role || ''
  }))
])

const stKerjaFilterOptions = computed(() => [
  { value: 'ALL', label: l('All Statuses', 'Semua Status') },
  { value: 'AKTIF', label: l('Permanent (Tetap)', 'Tetap (AKTIF)') },
  { value: 'KONTRAK', label: l('Contract (KONTRAK)', 'Kontrak') },
  { value: 'PROBATION', label: l('Probation', 'Masa Percobaan') },
  { value: 'NONAKTIF', label: l('Disabled / Nonaktif', 'Nonaktif / Disabled') },
  { value: 'RESIGN', label: l('Resigned', 'Berhenti') }
])

const cabangFilterOptions = computed(() => [
  { value: 'ALL', label: l('All Branches', 'Semua Cabang') },
  ...uniqueCabangList.value.map(c => ({ value: c, label: c }))
])

const karyawanSelectOptions = computed(() => [
  { value: '', label: l('-- Select from Registered Employees --', '-- Pilih dari Karyawan Terdaftar --') },
  ...karyawans.value.map(k => ({
    value: k.karyawan_id,
    label: `${k.nik} — ${k.nama}`,
    subLabel: `${k.departemen} | ${k.jabatan || ''}`
  }))
])

const levelSelectOptions = computed(() =>
  levels.value.map(lvl => ({
    value: lvl.level_id,
    label: l(`Level ${lvl.level_id}: ${lvl.level}`, `Tingkat ${lvl.level_id}: ${lvl.level}`),
    subLabel: lvl.keterangan || lvl.role || ''
  }))
)

const accountStatusOptions = computed(() => [
  { value: true, label: l('Active', 'Aktif') },
  { value: false, label: l('Inactive', 'Nonaktif') }
])

const jkOptions = computed(() => [
  { value: 'L', label: l('Male', 'Laki-laki') },
  { value: 'P', label: l('Female', 'Perempuan') }
])

const employeeStKerjaOptions = computed(() => [
  { value: 'AKTIF', label: l('Permanent (Tetap)', 'Tetap (Aktif)') },
  { value: 'KONTRAK', label: l('Contract (KONTRAK)', 'Kontrak') },
  { value: 'PROBATION', label: l('Probation Period', 'Masa Percobaan') },
  { value: 'NONAKTIF', label: l('Disabled / Inactive', 'Nonaktif / Disabled') },
  { value: 'RESIGN', label: l('Resigned', 'Berhenti / Resign') }
])

// API Loaders
async function fetchRbacData() {
  loading.value = true
  try {
    const { data } = await apiClient.get('/users')
    users.value = data.users || []
    levels.value = data.levels || []
    karyawans.value = data.karyawans || []
    permissionModules.value = data.permissionModules || []
    stats.value = data.stats || stats.value
    if (levels.value.length > 0 && !levels.value.some(l => l.level_id === selectedLevelId.value)) {
      selectedLevelId.value = levels.value[0].level_id
    }
  } catch (err) {
    console.error('Error fetching RBAC data:', err)
  } finally {
    loading.value = false
  }
}

async function fetchKaryawanList() {
  loadingKaryawan.value = true
  try {
    const { data } = await apiClient.get('/karyawan')
    karyawanList.value = data.karyawans || []
    if (data.stats) {
      karyawanStats.value = data.stats
    }
  } catch (err) {
    console.error('Error fetching Karyawan data:', err)
  } finally {
    loadingKaryawan.value = false
  }
}

async function loadLevelPermissions(levelId) {
  selectedLevelId.value = levelId
  try {
    const { data } = await apiClient.get(`/rbac/levels/${levelId}/access`)
    activePermissionKeys.value = new Set(data.activeKeys || [])
  } catch (err) {
    console.error('Error loading level access:', err)
  }
}

function selectLevelForMatrix(level) {
  if (!level) return
  activeSubTab.value = 'matrix'
  loadLevelPermissions(level.level_id)
}

function isPermissionActive(key) {
  if (selectedLevel.value?.is_admin) return true
  return activePermissionKeys.value.has(key)
}

function togglePermission(key) {
  if (selectedLevel.value?.is_admin) return
  if (activePermissionKeys.value.has(key)) {
    activePermissionKeys.value.delete(key)
  } else {
    activePermissionKeys.value.add(key)
  }
}

function toggleModuleAll(mod) {
  if (selectedLevel.value?.is_admin) return
  const allActive = mod.permissions.every(p => activePermissionKeys.value.has(p.key))
  if (allActive) {
    mod.permissions.forEach(p => activePermissionKeys.value.delete(p.key))
  } else {
    mod.permissions.forEach(p => activePermissionKeys.value.add(p.key))
  }
}

function selectAllPermissions() {
  if (selectedLevel.value?.is_admin) return
  permissionModules.value.forEach(mod => {
    mod.permissions.forEach(p => activePermissionKeys.value.add(p.key))
  })
}

function deselectAllPermissions() {
  if (selectedLevel.value?.is_admin) return
  activePermissionKeys.value.clear()
}

async function savePermissionMatrix() {
  if (!selectedLevel.value) return
  const ok = await confirmAction({
    title: l('Save Access Matrix?', 'Simpan Matriks Hak Akses?'),
    message: l('Are you sure you want to save the RBAC permission matrix changes?', 'Apakah Anda yakin ingin menyimpan perubahan matriks hak akses RBAC ini?'),
    confirmText: l('Yes, Save', 'Ya, Simpan'),
    variant: 'primary'
  })
  if (!ok) return

  savingMatrix.value = true
  feedbackMsg.value = ''
  try {
    const keysArray = Array.from(activePermissionKeys.value)
    await apiClient.post(`/rbac/levels/${selectedLevel.value.level_id}/access`, {
      controller_keys: keysArray
    })
    feedbackType.value = 'success'
    feedbackMsg.value = l('RBAC Access Matrix updated successfully.', 'Matriks Hak Akses RBAC berhasil diperbarui.')
    await fetchRbacData()
  } catch (err) {
    feedbackType.value = 'error'
    feedbackMsg.value = l('Failed to save access permissions.', err.response?.data?.message || 'Gagal menyimpan hak akses.')
  } finally {
    savingMatrix.value = false
  }
}

function openCreateLevelModal() {
  editingLevel.value = null
  levelForm.value = {
    level: '',
    role: '',
    keterangan: '',
    is_admin: false,
    controller_keys: ['dashboard/view']
  }
  showLevelModal.value = true
}

function openEditLevelModal(lvl) {
  editingLevel.value = lvl
  levelForm.value = {
    level: lvl.level,
    role: lvl.role || '',
    keterangan: lvl.keterangan || '',
    is_admin: Boolean(lvl.is_admin),
    controller_keys: []
  }
  showLevelModal.value = true
}

function toggleLevelFormPermission(key) {
  const idx = levelForm.value.controller_keys.indexOf(key)
  if (idx >= 0) {
    levelForm.value.controller_keys.splice(idx, 1)
  } else {
    levelForm.value.controller_keys.push(key)
  }
}

async function submitLevelForm() {
  savingLevel.value = true
  feedbackMsg.value = ''
  try {
    if (editingLevel.value) {
      await apiClient.put(`/rbac/levels/${editingLevel.value.level_id}`, {
        level: levelForm.value.level,
        role: levelForm.value.role,
        keterangan: levelForm.value.keterangan,
        is_admin: levelForm.value.is_admin
      })
      feedbackType.value = 'success'
      feedbackMsg.value = l('RBAC Role updated successfully.', 'Role RBAC berhasil diperbarui.')
      showLevelModal.value = false
      await fetchRbacData()
    } else {
      const { data } = await apiClient.post('/rbac/levels', levelForm.value)
      feedbackType.value = 'success'
      feedbackMsg.value = data.message || l('New RBAC Role & Rules created.', 'Role & Rules RBAC baru berhasil dibuat.')
      showLevelModal.value = false
      await fetchRbacData()
      if (data.level?.level_id) {
        await loadLevelPermissions(data.level.level_id)
      }
    }
  } catch (err) {
    feedbackType.value = 'error'
    feedbackMsg.value = err.response?.data?.message || l('Failed to save RBAC Role.', 'Gagal menyimpan Role RBAC.')
  } finally {
    savingLevel.value = false
  }
}

async function deleteLevelItem(lvl) {
  const ok = await confirmAction({
    title: l('Delete RBAC Role?', 'Hapus Role RBAC?'),
    message: l(`Delete role "${lvl.level}"? Make sure no users are still assigned to this role.`, `Hapus role "${lvl.level}"? Pastikan tidak ada user yang masih memakai role ini.`),
    confirmText: l('Yes, Delete', 'Ya, Hapus'),
    variant: 'danger'
  })
  if (!ok) return
  try {
    await apiClient.delete(`/rbac/levels/${lvl.level_id}`)
    feedbackType.value = 'success'
    feedbackMsg.value = l('RBAC Role deleted.', 'Role RBAC berhasil dihapus.')
    await fetchRbacData()
    if (levels.value.length > 0) {
      await loadLevelPermissions(levels.value[0].level_id)
    }
  } catch (err) {
    feedbackType.value = 'error'
    feedbackMsg.value = err.response?.data?.message || l('Failed to delete role.', 'Gagal menghapus role.')
  }
}

// User Modal Handlers
function openCreateUserModal() {
  editingUser.value = null
  const empLevel = levels.value.find(lv => lv.level === 'Employee / Participant')
  userForm.value = {
    name: '',
    username: '',
    email: '',
    password: 'password123',
    level_id: empLevel?.level_id || levels.value[0]?.level_id || null,
    karyawan_id: '',
    department: 'HC Learning & Development',
    branch: 'Kantor Pusat Sudirman',
    phone: '+62 811-',
    is_active: true,
    can_access_employee_portal: true,
    can_access_superapp: false
  }
  showUserModal.value = true
}

function openEditUserModal(user) {
  editingUser.value = user
  userForm.value = {
    name: user.name,
    username: user.email.split('@')[0],
    email: user.email,
    password: '',
    level_id: user.level_id || (user.level ? user.level.level_id : null),
    karyawan_id: user.karyawan_id || '',
    department: user.department || '',
    branch: user.branch || 'Kantor Pusat Sudirman',
    phone: user.phone || '',
    is_active: user.is_active,
    can_access_employee_portal: user.can_access_employee_portal !== undefined ? Boolean(user.can_access_employee_portal) : true,
    can_access_superapp: Boolean(user.can_access_superapp)
  }
  showUserModal.value = true
}

function onKaryawanSelectChange() {
  const selectedKaryawan = karyawans.value.find(k => k.karyawan_id === userForm.value.karyawan_id)
  if (selectedKaryawan) {
    if (!editingUser.value) {
      userForm.value.name = selectedKaryawan.nama
      userForm.value.email = selectedKaryawan.email
      userForm.value.username = selectedKaryawan.email.split('@')[0]
      userForm.value.department = selectedKaryawan.departemen
      userForm.value.branch = selectedKaryawan.kantor_cabang
    }
  }
}

async function submitUserForm() {
  const ok = await confirmAction({
    title: editingUser.value ? l('Update User?', 'Perbarui Pengguna?') : l('Save User?', 'Simpan Pengguna?'),
    message: l('Are you sure you want to save this user account data?', 'Apakah Anda yakin ingin menyimpan data akun pengguna ini?'),
    confirmText: l('Yes, Save', 'Ya, Simpan'),
    variant: 'primary'
  })
  if (!ok) return

  savingUser.value = true
  feedbackMsg.value = ''
  try {
    if (editingUser.value) {
      const payload = { ...userForm.value }
      if (!payload.password) delete payload.password
      await apiClient.put(`/users/${editingUser.value.id}`, payload)
      feedbackType.value = 'success'
      feedbackMsg.value = l('User updated successfully.', 'Pengguna berhasil diperbarui.')
    } else {
      await apiClient.post('/users', userForm.value)
      feedbackType.value = 'success'
      feedbackMsg.value = l('New user added successfully.', 'Pengguna baru berhasil ditambahkan.')
    }
    showUserModal.value = false
    await fetchRbacData()
  } catch (err) {
    feedbackType.value = 'error'
    feedbackMsg.value = l('Failed to save user data.', err.response?.data?.message || 'Gagal menyimpan data pengguna.')
  } finally {
    savingUser.value = false
  }
}

// User Delete Handlers
function openDeleteUserModal(user) {
  userToDelete.value = user
  showDeleteUserModal.value = true
}

async function confirmDeleteUser() {
  if (!userToDelete.value) return
  deletingUser.value = true
  feedbackMsg.value = ''
  try {
    await apiClient.delete(`/users/${userToDelete.value.id}`)
    feedbackType.value = 'success'
    feedbackMsg.value = l('User removed from system successfully.', 'Pengguna berhasil dihapus dari sistem.')
    showDeleteUserModal.value = false
    userToDelete.value = null
    await fetchRbacData()
  } catch (err) {
    feedbackType.value = 'error'
    feedbackMsg.value = l('Failed to delete user.', err.response?.data?.message || 'Gagal menghapus pengguna.')
  } finally {
    deletingUser.value = false
  }
}

// Master Karyawan Handlers (Dedicated Form Page)
function openCreateKaryawanPage() {
  editingKaryawan.value = null
  karyawanViewMode.value = 'create'
}

function openEditKaryawanPage(k) {
  editingKaryawan.value = k
  karyawanViewMode.value = 'edit'
}

async function handleKaryawanFormSaved(message) {
  karyawanViewMode.value = 'list'
  editingKaryawan.value = null
  feedbackType.value = 'success'
  feedbackMsg.value = message
  await fetchKaryawanList()
  await fetchRbacData()
}

function handleKaryawanFormCancel() {
  karyawanViewMode.value = 'list'
  editingKaryawan.value = null
}

function openDeleteKaryawanModal(k) {
  karyawanToDelete.value = k
  showDeleteKaryawanModal.value = true
}

async function confirmDeleteKaryawan() {
  if (!karyawanToDelete.value) return
  deletingKaryawan.value = true
  feedbackMsg.value = ''
  try {
    await apiClient.delete(`/karyawan/${karyawanToDelete.value.karyawan_id}`)
    feedbackType.value = 'success'
    feedbackMsg.value = l('Employee record deleted successfully.', 'Data karyawan berhasil dihapus.')
    showDeleteKaryawanModal.value = false
    karyawanToDelete.value = null
    await fetchKaryawanList()
    await fetchRbacData()
  } catch (err) {
    feedbackType.value = 'error'
    feedbackMsg.value = l('Failed to delete employee record.', err.response?.data?.message || 'Gagal menghapus data karyawan.')
  } finally {
    deletingKaryawan.value = false
  }
}

// Employee Master Excel Template / Export / Import
const karyawanFileInput = ref(null)
const importKaryawanLoading = ref(false)
const committingKaryawanImport = ref(false)
const showKaryawanImportModal = ref(false)
const showKaryawanImportGuideModal = ref(false)
const karyawanImportFileName = ref('')
const karyawanImportRows = ref([])
const karyawanImportPreview = ref(null)
const disableMissingOnImport = ref(true)
const importProgress = ref({
  active: false,
  pct: 0,
  title: '',
  subtitle: ''
})

function exportKaryawanExcel(isTemplate = false) {
  const headers = [
    'Employee ID',
    'Name',
    'Email',
    'Jabatan',
    'Divisi',
    'Direktorat',
    'Unit',
    'Grade',
    'Gender',
    'Status Kekaryawannan',
    'Join Date'
  ]

  const formatJoinDate = (val) => {
    if (!val) return ''
    return String(val).slice(0, 10)
  }

  const formatClientStatus = (st) => {
    if (!st || st === 'AKTIF') return 'Tetap'
    return st
  }

  const rows = isTemplate
    ? [
        [
          '03090883',
          'Contoh Nama Karyawan',
          'nama.karyawan@bankwoorisaudara.com',
          'Anggota Tim Operasional Pelatihan',
          'Divisi Learning & Development',
          'Kepatuhan',
          'Operasional Pelatihan',
          'B',
          'L',
          'Tetap',
          '2024-05-01'
        ]
      ]
    : filteredKaryawans.value.map((k) => [
        String(k.nik || ''),
        k.nama || '',
        k.email || '',
        k.jabatan || '',
        k.departemen || '',
        k.direktorat || '',
        k.unit || k.kantor_cabang || '',
        k.golongan || '',
        k.jk || 'L',
        formatClientStatus(k.st_kerja),
        formatJoinDate(k.tgl_masuk)
      ])

  const ws = XLSX.utils.aoa_to_sheet([headers, ...rows])
  // Force Employee ID column (col A) as text string so leading zeros are preserved in Excel
  for (let r = 1; r <= rows.length; r++) {
    const addr = XLSX.utils.encode_cell({ r, c: 0 })
    if (ws[addr]) {
      ws[addr].t = 's'
      ws[addr].v = String(ws[addr].v ?? '')
    }
  }
  ws['!cols'] = [
    { wch: 15 },
    { wch: 28 },
    { wch: 36 },
    { wch: 38 },
    { wch: 28 },
    { wch: 18 },
    { wch: 24 },
    { wch: 10 },
    { wch: 10 },
    { wch: 22 },
    { wch: 14 }
  ]
  const wb = XLSX.utils.book_new()
  XLSX.utils.book_append_sheet(wb, ws, 'Database Karyawan')
  const filename = isTemplate
    ? 'Template_Database_Karyawan_BWS.xlsx'
    : `Database_Karyawan_BWS_${new Date().toISOString().slice(0, 10)}.xlsx`
  XLSX.writeFile(wb, filename)
}

function openKaryawanImportGuideModal() {
  karyawanImportFileName.value = ''
  importProgress.value = { active: false, pct: 0, title: '', subtitle: '' }
  showKaryawanImportGuideModal.value = true
}

function triggerKaryawanImport() {
  karyawanFileInput.value?.click()
}

async function runKaryawanImportPreview() {
  if (!karyawanImportRows.value.length) return
  importKaryawanLoading.value = true
  feedbackMsg.value = ''
  importProgress.value = {
    active: true,
    pct: 55,
    title: l('Analyzing Employee Records...', 'Menganalisis Data Karyawan...'),
    subtitle: l('Checking existing Employee ID (NIK) for update deduplication & missing accounts.', 'Mencocokkan Employee ID (NIK) eksisting untuk mode update (anti-duplikasi) & deteksi akun nonaktif.')
  }
  try {
    const { data } = await apiClient.post('/karyawan/import', {
      mode: 'preview',
      disable_missing: disableMissingOnImport.value,
      rows: karyawanImportRows.value
    })
    importProgress.value.pct = 100
    await new Promise((resolve) => setTimeout(resolve, 220))
    karyawanImportPreview.value = data
    showKaryawanImportGuideModal.value = false
    showKaryawanImportModal.value = true
  } catch (err) {
    feedbackType.value = 'error'
    feedbackMsg.value = err.response?.data?.message || l('Failed to preview employee Excel import.', 'Gagal memproses preview import Excel karyawan.')
  } finally {
    importKaryawanLoading.value = false
    importProgress.value = { active: false, pct: 0, title: '', subtitle: '' }
  }
}

async function handleKaryawanImportFile(event) {
  const file = event.target.files?.[0]
  event.target.value = ''
  if (!file) return

  karyawanImportFileName.value = file.name
  importKaryawanLoading.value = true
  feedbackMsg.value = ''
  importProgress.value = {
    active: true,
    pct: 20,
    title: l(`Reading "${file.name}"...`, `Membaca file "${file.name}"...`),
    subtitle: l('Parsing workbook columns and preserving leading-zero Employee IDs.', 'Memetakan kolom Excel dan menjaga format awalan nol pada Employee ID (NIK).')
  }
  try {
    const buf = await file.arrayBuffer()
    const wb = XLSX.read(buf, { type: 'array' })
    const sheet = wb.Sheets[wb.SheetNames[0]]
    const aoa = XLSX.utils.sheet_to_json(sheet, { header: 1, defval: '' })
    if (!aoa || aoa.length < 2) {
      feedbackType.value = 'error'
      feedbackMsg.value = l('Excel file contains no data rows.', 'File Excel tidak memiliki baris data karyawan.')
      importProgress.value = { active: false, pct: 0, title: '', subtitle: '' }
      return
    }

    const norm = (v) => String(v ?? '').trim().toLowerCase()
    const headerRowIdx = aoa.findIndex((r) => r.some((c) => ['nik', 'employee id', 'employee_id'].includes(norm(c))))
    const hdrIdx = headerRowIdx >= 0 ? headerRowIdx : 0
    const headers = aoa[hdrIdx].map(norm)

    // Exact match first, then substring match so "name" doesn't match "bank name"
    const colIdx = (patterns) => {
      const exact = headers.findIndex((h) => patterns.includes(h))
      if (exact >= 0) return exact
      return headers.findIndex((h) => patterns.some((p) => h.includes(p)))
    }
    const iNik = colIdx(['employee id', 'employee_id', 'nik'])
    const iNama = colIdx(['name', 'full name', 'nama lengkap', 'nama'])
    const iNick = colIdx(['preferred name', 'nama panggilan'])
    const iEmail = colIdx(['email'])
    const iJob = colIdx(['jabatan', 'job title', 'position'])
    const iDept = colIdx(['divisi', 'department', 'departemen'])
    const iDirektorat = colIdx(['direktorat', 'directorate'])
    const iUnit = colIdx(['unit', 'work unit', 'unit kerja', 'branch', 'kantor cabang', 'branch office'])
    const iBranch = colIdx(['branch office', 'kantor cabang', 'branch'])
    const iGrade = colIdx(['grade', 'golongan'])
    const iJk = colIdx(['gender', 'jenis kelamin', 'jk'])
    const iStatus = colIdx(['status kekaryawannan', 'status kekaryawanan', 'employment status', 'status kerja', 'st_kerja', 'status'])
    const iJoinDate = colIdx(['join date', 'join_date', 'tanggal masuk', 'tgl_masuk', 'tgl masuk'])
    const iHp = colIdx(['mobile', 'phone', 'no hp', 'no. ponsel', 'hp'])
    const iTarget = colIdx(['target', 'target jam'])
    const iBank = colIdx(['bank name', 'nama bank'])
    const iAccNo = colIdx(['account number', 'no. rekening', 'no rekening'])
    const iAccName = colIdx(['account holder', 'nama rekening', 'account name'])
    const iEmpPortal = colIdx(['portal employee', 'employee portal'])
    const iSuperapp = colIdx(['superapp', 'superapps'])
    const iRole = colIdx(['rbac role', 'role'])

    // Format Excel date serial or string into YYYY-MM-DD for clear preview
    const formatExcelDate = (val) => {
      if (val === null || val === undefined || val === '') return ''
      if (typeof val === 'number' && val > 20000 && val < 80000) {
        const ms = Math.round((val - 25569) * 86400 * 1000)
        return new Date(ms).toISOString().slice(0, 10)
      }
      return String(val).trim()
    }

    // Read formatted text when available so numeric Employee IDs keep leading zeros (e.g. "03090883")
    const readSheetString = (rowIdx, col) => {
      if (col < 0) return ''
      const cell = sheet[XLSX.utils.encode_cell({ r: rowIdx, c: col })]
      if (cell && cell.w !== undefined && cell.w !== '') {
        return String(cell.w).trim()
      }
      return String(aoa[rowIdx]?.[col] ?? '').trim()
    }

    const parsed = []
    for (let i = hdrIdx + 1; i < aoa.length; i++) {
      const r = aoa[i]
      if (!r || r.every((c) => String(c ?? '').trim() === '')) continue
      const unitVal = iUnit >= 0 ? String(r[iUnit] ?? '').trim() : ''
      const branchVal = iBranch >= 0 ? String(r[iBranch] ?? '').trim() : unitVal
      parsed.push({
        row_no: i + 1,
        nik: readSheetString(i, iNik),
        nama: iNama >= 0 ? String(r[iNama] ?? '').trim() : '',
        nama_panggilan: iNick >= 0 ? String(r[iNick] ?? '').trim() : '',
        jk: iJk >= 0 ? String(r[iJk] ?? '').trim() : '',
        email: iEmail >= 0 ? String(r[iEmail] ?? '').trim() : '',
        hp: iHp >= 0 ? String(r[iHp] ?? '').trim() : '',
        departemen: iDept >= 0 ? String(r[iDept] ?? '').trim() : '',
        direktorat: iDirektorat >= 0 ? String(r[iDirektorat] ?? '').trim() : '',
        unit: unitVal,
        jabatan: iJob >= 0 ? String(r[iJob] ?? '').trim() : '',
        kantor_cabang: branchVal || unitVal,
        golongan: iGrade >= 0 ? String(r[iGrade] ?? '').trim() : '',
        st_kerja: iStatus >= 0 ? String(r[iStatus] ?? '').trim() : '',
        tgl_masuk: iJoinDate >= 0 ? formatExcelDate(r[iJoinDate]) : '',
        target_jam_pelatihan: iTarget >= 0 && r[iTarget] !== '' ? Number(r[iTarget]) : null,
        bank_name: iBank >= 0 ? String(r[iBank] ?? '').trim() : '',
        account_number: iAccNo >= 0 ? String(r[iAccNo] ?? '').trim() : '',
        account_name: iAccName >= 0 ? String(r[iAccName] ?? '').trim() : '',
        can_access_employee_portal: iEmpPortal >= 0 ? String(r[iEmpPortal] ?? '').trim() : '',
        can_access_superapp: iSuperapp >= 0 ? String(r[iSuperapp] ?? '').trim() : '',
        role_name: iRole >= 0 ? String(r[iRole] ?? '').trim() : ''
      })
    }

    if (!parsed.length) {
      feedbackType.value = 'error'
      feedbackMsg.value = l('No valid employee rows found in the Excel sheet.', 'Tidak ada baris karyawan valid pada sheet Excel.')
      importProgress.value = { active: false, pct: 0, title: '', subtitle: '' }
      return
    }

    karyawanImportRows.value = parsed
    await runKaryawanImportPreview()
  } catch (err) {
    feedbackType.value = 'error'
    feedbackMsg.value = err.response?.data?.message || l('Failed to parse Excel file.', 'Gagal membaca file Excel.')
    importProgress.value = { active: false, pct: 0, title: '', subtitle: '' }
  } finally {
    importKaryawanLoading.value = false
  }
}

async function commitKaryawanImport() {
  if (!karyawanImportRows.value.length) return
  committingKaryawanImport.value = true
  feedbackMsg.value = ''
  importProgress.value = {
    active: true,
    pct: 15,
    title: l('Starting Employee Master Import...', 'Memulai Proses Import Master Karyawan...'),
    subtitle: l('Upserting rows by NIK (updating existing NIK without duplicates)...', 'Memproses baris data (NIK eksisting otomatis di-update tanpa duplikasi)...')
  }

  const progressTimer = setInterval(() => {
    if (importProgress.value.pct < 82) {
      importProgress.value.pct = Math.min(82, importProgress.value.pct + 14)
      if (importProgress.value.pct >= 45) {
        importProgress.value.title = l('Syncing User Accounts & Portal Access...', 'Menyinkronkan Akun Login & Akses Portal...')
      }
      if (importProgress.value.pct >= 70) {
        importProgress.value.title = l('Updating Missing Employee Status...', 'Memeriksa Data Tidak Terdaftar...')
      }
    }
  }, 300)

  try {
    const { data } = await apiClient.post('/karyawan/import', {
      mode: 'commit',
      disable_missing: disableMissingOnImport.value,
      rows: karyawanImportRows.value
    })
    clearInterval(progressTimer)
    importProgress.value = {
      active: true,
      pct: 95,
      title: l('Refreshing Employee Directory...', 'Menyegarkan Tabel Master Karyawan...'),
      subtitle: l('Finalizing database changes.', 'Menyelesaikan sinkronisasi data.')
    }
    await fetchKaryawanList()
    await fetchRbacData()
    importProgress.value.pct = 100
    await new Promise((resolve) => setTimeout(resolve, 260))

    showKaryawanImportModal.value = false
    karyawanImportPreview.value = null
    karyawanImportRows.value = []
    feedbackType.value = 'success'
    feedbackMsg.value = data.message || l('Employee Master imported successfully.', 'Import Master Karyawan berhasil diproses.')
  } catch (err) {
    clearInterval(progressTimer)
    feedbackType.value = 'error'
    feedbackMsg.value = err.response?.data?.message || l('Failed to commit employee import.', 'Gagal menyimpan import data karyawan.')
  } finally {
    clearInterval(progressTimer)
    committingKaryawanImport.value = false
    importProgress.value = { active: false, pct: 0, title: '', subtitle: '' }
  }
}

function getInitials(name) {
  if (!name) return 'BW'
  const parts = name.split(' ')
  return parts.length > 1 ? (parts[0][0] + parts[1][0]).toUpperCase() : parts[0].slice(0, 2).toUpperCase()
}

function getRoleBadgeClass(level) {
  if (!level) return 'bg-gray-100 text-gray-700'
  if (level.is_admin || level.role === 'super_admin') return 'bg-[#002855] text-white'
  if (level.role === 'hc_checker') return 'bg-purple-100 text-purple-800 border-purple-200'
  if (level.role === 'hc_maker') return 'bg-blue-100 text-[#0067AC] border-blue-200'
  if (level.role === 'hcbp') return 'bg-sky-100 text-sky-800 border-sky-200'
  if (level.role === 'dept_head') return 'bg-indigo-100 text-indigo-800 border-indigo-200'
  if (level.role === 'facilitator') return 'bg-amber-100 text-amber-800 border-amber-200'
  if (level.role === 'executive') return 'bg-slate-800 text-white'
  return 'bg-[#EBF4FC] text-[#0067AC]'
}

const karyawanLoaded = ref(false)
const matrixLoaded = ref(false)

async function ensureSubTabData(tab) {
  if (tab === 'karyawan' && !karyawanLoaded.value) {
    karyawanLoaded.value = true
    await fetchKaryawanList()
  } else if (tab === 'matrix' && !matrixLoaded.value) {
    matrixLoaded.value = true
    await loadLevelPermissions(selectedLevel.value?.level_id || 1)
  }
}

watch(activeSubTab, (tab) => {
  if (tab !== 'karyawan') {
    karyawanViewMode.value = 'list'
    editingKaryawan.value = null
  }
  ensureSubTabData(tab)
})

onMounted(async () => {
  await fetchRbacData()
  await ensureSubTabData(activeSubTab.value)
})
</script>

<template>
  <div class="flex flex-col gap-6">

    <!-- Feedback Toast Banner -->
    <div v-if="feedbackMsg" class="w-full">
      <div
        class="px-4 py-3 rounded-2xl text-xs flex items-center justify-between shadow-xs border transition"
        :class="feedbackType === 'success' ? 'bg-blue-50 text-[#0067AC] border-blue-200' : 'bg-rose-50 text-rose-700 border-rose-200'"
      >
        <div class="flex items-center gap-2">
          <CheckCircle2 v-if="feedbackType === 'success'" class="w-4 h-4 shrink-0 text-[#0067AC]" />
          <AlertCircle v-else class="w-4 h-4 shrink-0 text-rose-600" />
          <span>{{ feedbackMsg }}</span>
        </div>
        <button @click="feedbackMsg = ''" class="font-bold text-sm hover:opacity-75">&times;</button>
      </div>
    </div>

    <!-- Quick Metrics Counters (Dynamic per active tab, hidden in full-page form) -->
    <div v-if="activeSubTab === 'karyawan' && karyawanViewMode === 'list'" class="grid grid-cols-2 sm:grid-cols-4 gap-4">
      <div class="bg-white rounded-2xl p-4 shadow-sm border border-gray-100 flex items-center gap-3">
        <div class="w-10 h-10 rounded-xl bg-blue-50 text-[#0067AC] flex items-center justify-center font-bold">
          <BadgeCheck class="w-5 h-5" />
        </div>
        <div>
          <p class="text-[11px] text-gray-400 font-medium">{{ l('Total Employees', 'Total Pegawai') }}</p>
          <p class="text-xl font-extrabold text-gray-900">{{ karyawanStats.total_karyawan }} {{ l('People', 'Orang') }}</p>
        </div>
      </div>

      <div class="bg-white rounded-2xl p-4 shadow-sm border border-gray-100 flex items-center gap-3">
        <div class="w-10 h-10 rounded-xl bg-emerald-50 text-emerald-700 flex items-center justify-center font-bold">
          <CheckCircle2 class="w-5 h-5" />
        </div>
        <div>
          <p class="text-[11px] text-gray-400 font-medium">{{ l('Employee Status', 'Status Pegawai') }}</p>
          <p class="text-xl font-extrabold text-gray-900">{{ karyawanStats.aktif_karyawan }} {{ l('Active', 'Aktif') }}</p>
        </div>
      </div>

      <div class="bg-white rounded-2xl p-4 shadow-sm border border-gray-100 flex items-center gap-3">
        <div class="w-10 h-10 rounded-xl bg-indigo-50 text-indigo-700 flex items-center justify-center font-bold">
          <Building class="w-5 h-5" />
        </div>
        <div>
          <p class="text-[11px] text-gray-400 font-medium">{{ l('Branch Offices', 'Kantor Cabang') }}</p>
          <p class="text-xl font-extrabold text-gray-900">{{ karyawanStats.total_cabang || 3 }} {{ l('Regions', 'Wilayah') }}</p>
        </div>
      </div>

      <div class="bg-white rounded-2xl p-4 shadow-sm border border-gray-100 flex items-center gap-3">
        <div class="w-10 h-10 rounded-xl bg-amber-50 text-amber-700 flex items-center justify-center font-bold">
          <Clock class="w-5 h-5" />
        </div>
        <div>
          <p class="text-[11px] text-gray-400 font-medium">{{ l('Annual Training Target', 'Target Jam Diklat') }}</p>
          <p class="text-xl font-extrabold text-gray-900">{{ karyawanStats.target_jam_avg }} {{ l('Hrs / Yr', 'Jam / Thn') }}</p>
        </div>
      </div>
    </div>

    <div v-else-if="activeSubTab !== 'karyawan'" class="grid grid-cols-2 sm:grid-cols-4 gap-4">
      <div class="bg-white rounded-2xl p-4 shadow-sm border border-gray-100 flex items-center gap-3">
        <div class="w-10 h-10 rounded-xl bg-blue-50 text-[#0067AC] flex items-center justify-center font-bold">
          <Users class="w-5 h-5" />
        </div>
        <div>
          <p class="text-[11px] text-gray-400 font-medium">{{ l('Total Users', 'Total Pengguna') }}</p>
          <p class="text-xl font-extrabold text-gray-900">{{ stats.total_users }} {{ l('Accounts', 'Akun') }}</p>
        </div>
      </div>

      <div class="bg-white rounded-2xl p-4 shadow-sm border border-gray-100 flex items-center gap-3">
        <div class="w-10 h-10 rounded-xl bg-emerald-50 text-emerald-700 flex items-center justify-center font-bold">
          <CheckCircle2 class="w-5 h-5" />
        </div>
        <div>
          <p class="text-[11px] text-gray-400 font-medium">{{ l('Account Status', 'Status Akun') }}</p>
          <p class="text-xl font-extrabold text-gray-900">{{ stats.active_users }} {{ l('Active', 'Aktif') }}</p>
        </div>
      </div>

      <div class="bg-white rounded-2xl p-4 shadow-sm border border-gray-100 flex items-center gap-3">
        <div class="w-10 h-10 rounded-xl bg-purple-50 text-purple-700 flex items-center justify-center font-bold">
          <ShieldCheck class="w-5 h-5" />
        </div>
        <div>
          <p class="text-[11px] text-gray-400 font-medium">{{ l('Role Levels', 'Tingkat Peran') }}</p>
          <p class="text-xl font-extrabold text-gray-900">{{ stats.total_levels }} {{ l('Levels', 'Tingkat') }}</p>
        </div>
      </div>

      <div class="bg-white rounded-2xl p-4 shadow-sm border border-gray-100 flex items-center gap-3">
        <div class="w-10 h-10 rounded-xl bg-sky-50 text-[#0067AC] flex items-center justify-center font-bold">
          <KeyRound class="w-5 h-5" />
        </div>
        <div>
          <p class="text-[11px] text-gray-400 font-medium">{{ l('Access Matrix', 'Matriks Hak Akses') }}</p>
          <p class="text-xl font-extrabold text-gray-900">{{ stats.total_permissions }} {{ l('Rules', 'Aturan') }}</p>
        </div>
      </div>
    </div>

    <!-- ============================================================= -->
    <!-- TAB 1: KELOLA PENGGUNA (USER MANAGEMENT)                      -->
    <!-- ============================================================= -->
    <div v-if="activeSubTab === 'users'" class="bg-white rounded-3xl p-5 shadow-sm border border-gray-100 flex flex-col gap-4">
      
      <!-- Action & Search Bar -->
      <div class="flex flex-col sm:flex-row items-stretch sm:items-center justify-between gap-3">
        <div class="flex items-center gap-2 flex-1 max-w-lg">
          <div class="relative flex-1">
            <Search class="w-4 h-4 text-gray-400 absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none" />
            <input
              v-model="searchQuery"
              type="text"
              :placeholder="l('Search name, NIK, email, or division...', 'Cari nama, NIK, email, atau divisi...')"
              class="w-full bg-[#f4f6f5] focus:bg-white text-xs text-gray-800 rounded-full pl-9 pr-4 py-2 border border-transparent focus:border-[#0067AC] focus:outline-none transition"
            />
          </div>

          <!-- Role Filter Dropdown -->
          <div class="min-w-[180px]">
            <AppSearchableSelect
              v-model="selectedRoleFilter"
              :options="roleFilterOptions"
              :placeholder="l('All Roles...', 'Semua Peran...')"
              :search-placeholder="l('Search role...', 'Cari peran...')"
              input-class="rounded-full bg-[#f4f6f5] py-2 px-3 border-transparent"
            />
          </div>
        </div>

        <AppButton
          variant="primary"
          pill
          icon="user-plus"
          @click="openCreateUserModal"
        >
          {{ l('Add New User', 'Tambah Pengguna Baru') }}
        </AppButton>
      </div>

      <!-- Users Table -->
      <div class="overflow-x-auto rounded-2xl border border-gray-100">
        <table class="w-full text-left border-collapse text-xs">
          <thead>
            <tr class="bg-[#f8faf9] text-gray-500 font-bold uppercase tracking-wider text-[10px] border-b border-gray-100">
              <th class="py-3 px-4">{{ l('User & Account', 'Pengguna & Akun') }}</th>
              <th class="py-3 px-4">{{ l('Employee & NIK', 'Karyawan & NIK') }}</th>
              <th class="py-3 px-4">{{ l('Role (User Level)', 'Peran (Role RBAC)') }}</th>
              <th class="py-3 px-4">{{ l('App Access', 'Akses Aplikasi') }}</th>
              <th class="py-3 px-4">{{ l('Department & Branch', 'Departemen & Cabang') }}</th>
              <th class="py-3 px-4">{{ l('Status', 'Status') }}</th>
              <th class="py-3 px-4 text-right">{{ l('Actions', 'Aksi') }}</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-gray-100">
            <tr
              v-for="u in filteredUsers"
              :key="u.id"
              class="hover:bg-blue-50/40 transition"
            >
              <!-- Avatar & Name -->
              <td class="py-3 px-4">
                <div class="flex items-center gap-3">
                  <div class="w-9 h-9 rounded-full bg-[#EBF4FC] text-[#0067AC] font-bold text-xs flex items-center justify-center ring-2 ring-[#0067AC]/20 shrink-0">
                    {{ getInitials(u.name) }}
                  </div>
                  <div>
                    <p class="font-bold text-gray-900 leading-tight">{{ u.name }}</p>
                    <p class="text-[11px] text-gray-400 font-mono">{{ u.email }}</p>
                  </div>
                </div>
              </td>

              <!-- Karyawan & NIK -->
              <td class="py-3 px-4">
                <div v-if="u.karyawan">
                  <span class="font-mono font-bold text-[#0067AC] text-xs block">{{ u.karyawan.nik }}</span>
                  <span class="text-[11px] text-gray-400">{{ u.karyawan.jabatan || l('BWS Employee', 'Pegawai BWS') }}</span>
                </div>
                <div v-else>
                  <span class="font-mono text-gray-400 text-xs">{{ u.nik || '-' }}</span>
                </div>
              </td>

              <!-- Role / Level -->
              <td class="py-3 px-4">
                <span
                  class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-xs font-bold border"
                  :class="getRoleBadgeClass(u.level)"
                >
                  <Crown v-if="u.level?.is_admin" class="w-3 h-3 text-amber-300" />
                  <ShieldCheck v-else class="w-3 h-3" />
                  <span>{{ u.level?.level || u.role_name }}</span>
                </span>
              </td>

              <!-- App Access Flags -->
              <td class="py-3 px-4">
                <div class="flex flex-wrap items-center gap-1">
                  <span
                    class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-bold border"
                    :class="(u.can_access_employee_portal ?? true) ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : 'bg-gray-100 text-gray-400 border-gray-200'"
                  >
                    <Check v-if="u.can_access_employee_portal ?? true" class="w-2.5 h-2.5" />
                    <X v-else class="w-2.5 h-2.5" />
                    <span>Employee</span>
                  </span>
                  <span
                    class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-bold border"
                    :class="u.can_access_superapp ? 'bg-[#EBF4FC] text-[#0067AC] border-blue-200' : 'bg-gray-100 text-gray-400 border-gray-200'"
                  >
                    <Check v-if="u.can_access_superapp" class="w-2.5 h-2.5" />
                    <X v-else class="w-2.5 h-2.5" />
                    <span>Superapps</span>
                  </span>
                </div>
              </td>

              <!-- Department -->
              <td class="py-3 px-4">
                <p class="font-medium text-gray-800">{{ u.department || l('Sudirman Head Office', 'Kantor Pusat Sudirman') }}</p>
                <p class="text-[11px] text-gray-400">{{ u.branch || l('Head Office', 'Kantor Pusat') }}</p>
              </td>

              <!-- Status -->
              <td class="py-3 px-4">
                <span
                  v-if="u.is_active"
                  class="inline-flex items-center gap-1 text-[11px] font-bold px-2.5 py-0.5 rounded-full bg-emerald-50 text-emerald-700 border border-emerald-200"
                >
                  <span class="w-1.5 h-1.5 rounded-full bg-emerald-500"></span>
                  {{ l('Active', 'Aktif') }}
                </span>
                <span
                  v-else
                  class="inline-flex items-center gap-1 text-[11px] font-bold px-2.5 py-0.5 rounded-full bg-rose-50 text-rose-700 border border-rose-200"
                >
                  <span class="w-1.5 h-1.5 rounded-full bg-rose-500"></span>
                  {{ l('Disabled', 'Nonaktif') }}
                </span>
              </td>

              <!-- Action (Edit, Delete, RBAC) -->
              <td class="py-3 px-4 text-right">
                <div class="flex items-center justify-end gap-1.5">
                  <!-- Edit Button -->
                  <button
                    @click="openEditUserModal(u)"
                    class="p-1.5 rounded-lg text-gray-500 hover:text-[#0067AC] hover:bg-blue-50 transition"
                    :title="l('Edit User', 'Ubah Pengguna')"
                  >
                    <Edit2 class="w-3.5 h-3.5" />
                  </button>

                  <!-- Delete Button -->
                  <button
                    @click="openDeleteUserModal(u)"
                    class="p-1.5 rounded-lg text-rose-500 hover:text-rose-700 hover:bg-rose-50 transition"
                    :title="l('Delete User', 'Hapus Pengguna')"
                  >
                    <Trash2 class="w-3.5 h-3.5" />
                  </button>

                  <!-- RBAC Matrix Button -->
                  <button
                    @click="selectLevelForMatrix(u.level)"
                    class="px-2.5 py-1 rounded-full text-[11px] font-bold bg-[#EBF4FC] text-[#0067AC] hover:bg-blue-100 transition"
                    :title="l('Open RBAC Matrix for this role', 'Buka Matriks RBAC untuk peran ini')"
                  >
                    RBAC
                  </button>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

    </div>

    <!-- ============================================================= -->
    <!-- TAB 2: MASTER KARYAWAN (BANK WOORI SAUDARA EMPLOYEE MASTER)   -->
    <!-- ============================================================= -->
    <EmployeeFormPage
      v-if="activeSubTab === 'karyawan' && karyawanViewMode !== 'list'"
      :editing-karyawan="editingKaryawan"
      :levels="levels"
      :jk-options="jkOptions"
      :employee-st-kerja-options="employeeStKerjaOptions"
      :level-select-options="levelSelectOptions"
      @saved="handleKaryawanFormSaved"
      @cancel="handleKaryawanFormCancel"
    />

    <div v-else-if="activeSubTab === 'karyawan'" class="bg-white rounded-3xl p-5 shadow-sm border border-gray-100 flex flex-col gap-4">
      
      <!-- Action & Search Bar -->
      <div class="flex flex-col sm:flex-row items-stretch sm:items-center justify-between gap-3">
        <div class="flex items-center gap-2 flex-1 max-w-xl">
          <div class="relative flex-1">
            <Search class="w-4 h-4 text-gray-400 absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none" />
            <input
              v-model="searchKaryawan"
              type="text"
              :placeholder="l('Search employee name, NIK, position, or branch...', 'Cari nama karyawan, NIK, jabatan, atau cabang...')"
              class="w-full bg-[#f4f6f5] focus:bg-white text-xs text-gray-800 rounded-full pl-9 pr-4 py-2 border border-transparent focus:border-[#0067AC] focus:outline-none transition"
            />
          </div>

          <!-- Status Kerja Filter Dropdown -->
          <div class="min-w-[150px]">
            <AppSearchableSelect
              v-model="filterStKerja"
              :options="stKerjaFilterOptions"
              :placeholder="l('All Statuses...', 'Semua Status...')"
              :search-placeholder="l('Search status...', 'Cari status...')"
              input-class="rounded-full bg-[#f4f6f5] py-2 px-3 border-transparent"
            />
          </div>

          <!-- Cabang Filter Dropdown -->
          <div class="min-w-[170px]">
            <AppSearchableSelect
              v-model="filterCabang"
              :options="cabangFilterOptions"
              :placeholder="l('All Branches...', 'Semua Cabang...')"
              :search-placeholder="l('Search branch...', 'Cari cabang...')"
              input-class="rounded-full bg-[#f4f6f5] py-2 px-3 border-transparent"
            />
          </div>
        </div>

        <div class="flex flex-wrap items-center gap-2">
          <input ref="karyawanFileInput" type="file" accept=".xlsx,.xls" class="hidden" @change="handleKaryawanImportFile" />
          <button
            type="button"
            @click="exportKaryawanExcel(true)"
            class="px-3.5 py-2 rounded-full bg-gray-100 hover:bg-gray-200 text-gray-700 font-bold text-xs flex items-center gap-1.5 transition cursor-pointer"
          >
            <Download class="w-3.5 h-3.5" />
            <span>{{ l('Template .xlsx', 'Template .xlsx') }}</span>
          </button>
          <button
            type="button"
            @click="openKaryawanImportGuideModal"
            :disabled="importKaryawanLoading"
            class="px-3.5 py-2 rounded-full bg-[#EBF4FC] hover:bg-blue-100 text-[#0067AC] font-bold text-xs flex items-center gap-1.5 transition cursor-pointer disabled:opacity-50"
          >
            <Upload class="w-3.5 h-3.5" />
            <span>{{ l('Import Excel', 'Import Excel') }}</span>
          </button>
          <button
            type="button"
            @click="exportKaryawanExcel(false)"
            class="px-3.5 py-2 rounded-full bg-emerald-600 hover:bg-emerald-700 text-white font-bold text-xs flex items-center gap-1.5 transition cursor-pointer"
          >
            <FileSpreadsheet class="w-3.5 h-3.5" />
            <span>{{ l('Export .xlsx', 'Export .xlsx') }}</span>
          </button>
          <AppButton
            variant="primary"
            pill
            icon="user-plus"
            @click="openCreateKaryawanPage"
          >
            {{ l('Add New Employee', 'Tambah Karyawan Baru') }}
          </AppButton>
        </div>
      </div>

      <!-- Karyawan Data Table -->
      <div class="overflow-x-auto rounded-2xl border border-gray-100">
        <table class="w-full text-left border-collapse text-xs">
          <thead>
            <tr class="bg-[#f8faf9] text-gray-500 font-bold uppercase tracking-wider text-[10px] border-b border-gray-100">
              <th class="py-3 px-4">{{ l('Employee ID (NIK) & Name', 'Employee ID (NIK) & Nama') }}</th>
              <th class="py-3 px-4">{{ l('Jabatan & Divisi', 'Jabatan & Divisi') }}</th>
              <th class="py-3 px-4">{{ l('Direktorat, Unit & Grade', 'Direktorat, Unit & Grade') }}</th>
              <th class="py-3 px-4">{{ l('Status & Join Date', 'Status & Join Date') }}</th>
              <th class="py-3 px-4">{{ l('Training Target', 'Target Diklat') }}</th>
              <th class="py-3 px-4">{{ l('Login Account', 'Akun Pengguna') }}</th>
              <th class="py-3 px-4 text-right">{{ l('Actions', 'Aksi') }}</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-gray-100">
            <tr
              v-for="k in filteredKaryawans"
              :key="k.karyawan_id"
              class="hover:bg-blue-50/40 transition"
            >
              <!-- Avatar & Name -->
              <td class="py-3 px-4">
                <div class="flex items-center gap-3">
                  <div class="w-9 h-9 rounded-full bg-[#EBF4FC] text-[#0067AC] font-bold text-xs flex items-center justify-center ring-2 ring-[#0067AC]/20 shrink-0">
                    {{ getInitials(k.nama) }}
                  </div>
                  <div>
                    <p class="font-bold text-gray-900 leading-tight">{{ k.nama }}</p>
                    <div class="flex items-center gap-2 mt-0.5">
                      <span class="font-mono text-[#0067AC] font-extrabold text-[11px]">{{ k.nik }}</span>
                      <span class="text-[10px] text-gray-400">{{ k.jk === 'L' ? l('Male', 'Laki-laki') : l('Female', 'Perempuan') }}</span>
                    </div>
                  </div>
                </div>
              </td>

              <!-- Department & Position -->
              <td class="py-3 px-4">
                <p class="font-bold text-gray-800">{{ k.jabatan || 'Staff' }}</p>
                <p class="text-[11px] text-gray-400">{{ k.departemen }}</p>
              </td>

              <!-- Directorate, Unit & Grade -->
              <td class="py-3 px-4">
                <p class="font-medium text-gray-800">{{ k.unit || k.kantor_cabang || '-' }}</p>
                <div class="flex flex-wrap items-center gap-1.5 mt-0.5">
                  <span v-if="k.direktorat" class="text-[10px] font-semibold text-[#0067AC]">{{ k.direktorat }}</span>
                  <span class="text-[10px] font-mono px-2 py-0.5 rounded-md bg-gray-100 text-gray-600 inline-block">
                    {{ l('Grade:', 'Grade:') }} {{ k.golongan || '-' }}
                  </span>
                </div>
              </td>

              <!-- Status Kerja & Join Date -->
              <td class="py-3 px-4">
                <span
                  class="inline-flex items-center gap-1 text-[11px] font-bold px-2.5 py-0.5 rounded-full border"
                  :class="k.st_kerja === 'AKTIF' && k.is_active !== false ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : (k.st_kerja === 'NONAKTIF' || k.st_kerja === 'RESIGN' || k.is_active === false) ? 'bg-rose-50 text-rose-700 border-rose-200' : 'bg-amber-50 text-amber-700 border-amber-200'"
                >
                  <span class="w-1.5 h-1.5 rounded-full" :class="k.st_kerja === 'AKTIF' && k.is_active !== false ? 'bg-emerald-500' : (k.st_kerja === 'NONAKTIF' || k.st_kerja === 'RESIGN' || k.is_active === false) ? 'bg-rose-500' : 'bg-amber-500'"></span>
                  {{ k.st_kerja === 'AKTIF' && k.is_active !== false ? l('Tetap', 'Tetap') : k.st_kerja === 'KONTRAK' ? 'KONTRAK' : k.st_kerja === 'PROBATION' ? 'PROBATION' : k.st_kerja === 'RESIGN' ? l('RESIGNED', 'BERHENTI') : l('DISABLED', 'NONAKTIF') }}
                </span>
                <p v-if="k.tgl_masuk" class="text-[10px] font-mono text-gray-400 mt-1">
                  {{ l('Join:', 'Masuk:') }} {{ String(k.tgl_masuk).slice(0, 10) }}
                </p>
              </td>

              <!-- Target Diklat -->
              <td class="py-3 px-4">
                <div class="flex items-center gap-1.5">
                  <span class="font-mono font-extrabold text-[#0067AC]">{{ k.target_jam_pelatihan || 20 }}</span>
                  <span class="text-[10px] text-gray-400">{{ l('Hrs/Yr', 'Jam/Thn') }}</span>
                </div>
              </td>

              <!-- Linked User Account & Portal Flags -->
              <td class="py-3 px-4">
                <div v-if="k.user" class="space-y-1">
                  <div v-if="k.user.is_active === false" class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-extrabold bg-rose-100 text-rose-700 border border-rose-200">
                    <span>USER DISABLED</span>
                  </div>
                  <div class="flex flex-wrap items-center gap-1">
                    <span
                      class="inline-flex items-center gap-0.5 text-[10px] font-bold px-2 py-0.5 rounded-full border"
                      :class="(k.user.can_access_employee_portal ?? true) ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : 'bg-gray-100 text-gray-400 border-gray-200'"
                    >
                      <Check v-if="k.user.can_access_employee_portal ?? true" class="w-2.5 h-2.5" />
                      <X v-else class="w-2.5 h-2.5" />
                      <span>Emp</span>
                    </span>
                    <span
                      class="inline-flex items-center gap-0.5 text-[10px] font-bold px-2 py-0.5 rounded-full border"
                      :class="k.user.can_access_superapp ? 'bg-[#EBF4FC] text-[#0067AC] border-blue-200' : 'bg-gray-100 text-gray-400 border-gray-200'"
                    >
                      <Check v-if="k.user.can_access_superapp" class="w-2.5 h-2.5" />
                      <X v-else class="w-2.5 h-2.5" />
                      <span>Superapp</span>
                    </span>
                  </div>
                  <span class="text-[10px] font-semibold text-gray-600 block">{{ k.user.level?.level || k.user.role_name }}</span>
                  <span class="text-[10px] font-mono text-gray-400 block truncate max-w-[160px]">{{ k.user.email }}</span>
                </div>
                <span
                  v-else
                  class="text-[10px] text-amber-600 font-semibold italic"
                >
                  {{ l('Auto-sync on save', 'Otomatis sinkron saat simpan') }}
                </span>
              </td>

              <!-- Action (Edit & Delete) -->
              <td class="py-3 px-4 text-right">
                <div class="flex items-center justify-end gap-1.5">
                  <button
                    @click="openEditKaryawanPage(k)"
                    class="p-1.5 rounded-lg text-gray-500 hover:text-[#0067AC] hover:bg-blue-50 transition"
                    :title="l('Edit Employee Data', 'Ubah Data Karyawan')"
                  >
                    <Edit2 class="w-3.5 h-3.5" />
                  </button>

                  <button
                    @click="openDeleteKaryawanModal(k)"
                    class="p-1.5 rounded-lg text-rose-500 hover:text-rose-700 hover:bg-rose-50 transition"
                    :title="l('Delete Employee', 'Hapus Karyawan')"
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

    <!-- ============================================================= -->
    <!-- TAB 3: TINGKAT PERAN (USER LEVEL MANAGEMENT)                   -->
    <!-- ============================================================= -->
    <div v-else-if="activeSubTab === 'levels'" class="flex flex-col gap-4">
      <div class="flex items-center justify-between bg-white rounded-3xl p-4 border border-gray-100 shadow-xs">
        <div>
          <h3 class="text-sm font-extrabold text-gray-900">{{ l('RBAC Roles & Rule Profiles', 'Daftar Role & Profil Rules RBAC') }}</h3>
          <p class="text-[11px] text-gray-500">{{ l('Create new roles/rules and configure their checklist permissions in the Access Matrix.', 'Buat role/rules baru dan centang hak aksesnya pada Matriks Hak Akses.') }}</p>
        </div>
        <button
          type="button"
          @click="openCreateLevelModal"
          class="bg-[#0067AC] hover:bg-[#00528c] text-white px-4 py-2 rounded-full text-xs font-bold flex items-center gap-1.5 shadow-xs cursor-pointer"
        >
          <Plus class="w-3.5 h-3.5" />
          <span>{{ l('Create Role / Rule', 'Buat Role / Rule') }}</span>
        </button>
      </div>

      <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-4">
        <div
          v-for="lvl in levels"
          :key="lvl.level_id"
          class="bg-white rounded-3xl p-5 shadow-sm border border-gray-100 flex flex-col justify-between hover:shadow-md transition group"
        >
          <div>
            <div class="flex items-start justify-between mb-3">
              <span
                class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-[10px] font-mono font-bold uppercase tracking-wider"
                :class="lvl.is_admin ? 'bg-[#002855] text-white' : 'bg-gray-100 text-gray-700'"
              >
                {{ l(`Level #${lvl.level_id}`, `Tingkat #${lvl.level_id}`) }} • {{ lvl.role }}
              </span>
              <span v-if="lvl.is_admin" class="text-amber-500" :title="l('Administrator (Full Access)', 'Administrator (Akses Penuh)')">
                <Crown class="w-4 h-4 fill-amber-400 text-amber-500" />
              </span>
            </div>

            <h3 class="font-extrabold text-base text-gray-900 group-hover:text-[#0067AC] transition">
              {{ lvl.level }}
            </h3>
            <p class="text-xs text-gray-500 mt-1 line-clamp-3 leading-relaxed">
              {{ lvl.keterangan || l('Operational banking role at Bank Woori Saudara.', 'Peran operasional perbankan di Bank Woori Saudara.') }}
            </p>
          </div>

          <div class="mt-5 pt-3 border-t border-gray-100 flex items-center justify-between gap-2">
            <div class="leading-tight">
              <span class="text-xs font-bold text-gray-900 block">{{ lvl.users_count || 0 }} {{ l('Users', 'Pengguna') }}</span>
              <span class="text-[10px] text-gray-400 font-medium">
                {{ lvl.is_admin ? l('Full Access (All)', 'Akses Penuh (Semua)') : (lvl.accesses_count || (lvl.accesses ? lvl.accesses.length : 0)) + ' ' + l('Rules', 'Rules') }}
              </span>
            </div>

            <div class="flex items-center gap-1">
              <button
                type="button"
                @click="openEditLevelModal(lvl)"
                class="p-1.5 rounded-full text-gray-400 hover:text-[#0067AC] hover:bg-blue-50 transition cursor-pointer"
                :title="l('Edit Role', 'Ubah Role')"
              >
                <Edit2 class="w-3.5 h-3.5" />
              </button>
              <button
                v-if="!(lvl.is_admin && lvl.level === 'Super Admin')"
                type="button"
                @click="deleteLevelItem(lvl)"
                class="p-1.5 rounded-full text-gray-400 hover:text-rose-600 hover:bg-rose-50 transition cursor-pointer"
                :title="l('Delete Role', 'Hapus Role')"
              >
                <Trash2 class="w-3.5 h-3.5" />
              </button>
              <button
                @click="selectLevelForMatrix(lvl)"
                class="px-3 py-1.5 rounded-full text-xs font-bold bg-[#EBF4FC] text-[#0067AC] hover:bg-[#0067AC] hover:text-white transition flex items-center gap-1 shadow-2xs cursor-pointer"
              >
                <span>{{ l('Rules', 'Rules') }}</span>
                <ChevronRight class="w-3 h-3" />
              </button>
            </div>
          </div>
        </div>
      </div>

    </div>

    <!-- ============================================================= -->
    <!-- TAB 4: MATRIKS HAK AKSES (RBAC PERMISSION MATRIX)             -->
    <!-- ============================================================= -->
    <div v-else-if="activeSubTab === 'matrix'" class="flex flex-col gap-5">
      
      <!-- Role Selector Top Bar -->
      <div class="bg-white rounded-3xl p-5 shadow-sm border border-gray-100 flex flex-col lg:flex-row lg:items-center justify-between gap-4">
        
        <div>
          <span class="text-[10px] font-bold text-gray-400 uppercase tracking-wider block mb-1">{{ l('Select Role / Rule Profile to Configure', 'Pilih Role / Profil Rules untuk Dikonfigurasi') }}</span>
          <div class="flex flex-wrap items-center gap-1.5">
            <button
              v-for="lvl in levels"
              :key="lvl.level_id"
              @click="loadLevelPermissions(lvl.level_id)"
              class="px-3.5 py-1.5 rounded-full text-xs font-bold transition flex items-center gap-1.5 cursor-pointer"
              :class="selectedLevelId === lvl.level_id ? 'bg-[#0067AC] text-white shadow-xs' : 'bg-[#f4f6f5] text-gray-700 hover:bg-gray-200'"
            >
              <Crown v-if="lvl.is_admin" class="w-3 h-3 text-amber-300" />
              <span>{{ lvl.level }}</span>
            </button>
            <button
              type="button"
              @click="openCreateLevelModal"
              class="px-3 py-1.5 rounded-full text-xs font-bold bg-emerald-50 hover:bg-emerald-100 text-emerald-700 border border-emerald-200 flex items-center gap-1 cursor-pointer"
            >
              <Plus class="w-3.5 h-3.5" />
              <span>{{ l('Create Role / Rule', 'Buat Role / Rule') }}</span>
            </button>
          </div>
        </div>

        <!-- Action Buttons (Select All / Deselect All / Save) -->
        <div v-if="!selectedLevel?.is_admin" class="flex items-center gap-2 self-end lg:self-auto shrink-0">
          <button
            @click="selectAllPermissions"
            class="px-3 py-1.5 rounded-full text-xs font-semibold bg-[#f4f6f5] hover:bg-gray-200 text-gray-700 transition"
          >
            {{ l('Select All', 'Pilih Semua') }}
          </button>
          <button
            @click="deselectAllPermissions"
            class="px-3 py-1.5 rounded-full text-xs font-semibold bg-[#f4f6f5] hover:bg-gray-200 text-gray-700 transition"
          >
            {{ l('Deselect All', 'Batal Semua') }}
          </button>
          <button
            @click="savePermissionMatrix"
            :disabled="savingMatrix"
            class="bg-[#0067AC] hover:bg-[#00528c] text-white px-5 py-2 rounded-full text-xs font-bold transition flex items-center gap-1.5 shadow-sm disabled:opacity-50"
          >
            <RefreshCw v-if="savingMatrix" class="w-3.5 h-3.5 animate-spin" />
            <Save v-else class="w-3.5 h-3.5" />
            <span>{{ l('Save Access Matrix', 'Simpan Matriks Hak Akses') }}</span>
          </button>
        </div>

      </div>

      <!-- Administrator Exclusive Card Banner (Persis seperti LDMS) -->
      <div
        v-if="selectedLevel?.is_admin"
        class="bg-gradient-to-r from-[#002855] via-[#003876] to-[#0067AC] rounded-3xl p-6 text-white shadow-md flex items-center gap-4"
      >
        <div class="w-12 h-12 rounded-2xl bg-white/10 flex items-center justify-center shrink-0 border border-white/20">
          <Crown class="w-6 h-6 text-amber-300" />
        </div>
        <div>
          <h4 class="font-extrabold text-sm sm:text-base">{{ l('Super Administrator Role (Full Authority)', 'Peran Super Administrator (Otoritas Penuh)') }}</h4>
          <p class="text-xs text-blue-100 mt-1">
            {{ l('Per LDMS banking architecture standards, the Administrator role automatically holds full bypass access to all menus, controllers, Maker-Checker authorizations, and audit logs without manual matrix configuration.', 'Sesuai standar arsitektur perbankan LDMS, peran Administrator memiliki akses penuh secara otomatis ke seluruh menu, pengendali sistem, otorisasi pembuat-pemeriksa, dan log audit tanpa perlu konfigurasi matriks manual.') }}
          </p>
        </div>
      </div>

      <!-- Module & Controller Grid -->
      <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
        <div
          v-for="mod in permissionModules"
          :key="mod.code"
          class="bg-white rounded-3xl p-5 shadow-sm border border-gray-100 flex flex-col justify-between"
        >
          <div>
            <!-- Module Title & Select All Module Switch -->
            <div class="flex items-center justify-between pb-3 border-b border-gray-100 mb-3">
              <div>
                <h4 class="font-extrabold text-sm text-gray-900">{{ mod.name }}</h4>
                <p class="text-[11px] text-gray-400">{{ mod.description }}</p>
              </div>

              <button
                v-if="!selectedLevel?.is_admin"
                @click="toggleModuleAll(mod)"
                class="text-[11px] font-bold text-[#0067AC] hover:underline"
              >
                {{ l('Toggle Module', 'Pilih / Batal Modul') }}
              </button>
            </div>

            <!-- Permission Items -->
            <div class="space-y-2">
              <div
                v-for="perm in mod.permissions"
                :key="perm.key"
                @click="togglePermission(perm.key)"
                class="p-2.5 rounded-2xl transition flex items-start gap-3 cursor-pointer select-none"
                :class="isPermissionActive(perm.key) ? 'bg-[#EBF4FC]/70 border border-[#00A0E9]/30' : 'bg-[#f8faf9] border border-transparent hover:bg-gray-100'"
              >
                <!-- Checkbox -->
                <div class="mt-0.5 shrink-0">
                  <div
                    class="w-4 h-4 rounded-md flex items-center justify-center transition border"
                    :class="isPermissionActive(perm.key) ? 'bg-[#0067AC] border-[#0067AC] text-white' : 'bg-white border-gray-300'"
                  >
                    <Check v-if="isPermissionActive(perm.key)" class="w-3 h-3 stroke-[3]" />
                  </div>
                </div>

                <!-- Label & Key -->
                <div class="flex-1 min-w-0">
                  <div class="flex items-center justify-between">
                    <p class="font-bold text-xs" :class="isPermissionActive(perm.key) ? 'text-[#002855]' : 'text-gray-700'">
                      {{ perm.name }}
                    </p>
                    <span class="text-[10px] font-mono text-gray-400">{{ perm.key }}</span>
                  </div>
                  <p class="text-[10px] text-gray-500 mt-0.5 leading-tight">{{ perm.desc }}</p>
                </div>
              </div>
            </div>
          </div>
        </div>
      </div>

    </div>

    <!-- ============================================================= -->
    <!-- MODAL 1: TAMBAH / EDIT PENGGUNA (USER MODAL)                  -->
    <!-- ============================================================= -->
    <div
      v-if="showUserModal"
      class="fixed inset-0 z-50 bg-black/40 backdrop-blur-xs flex items-center justify-center p-4"
    >
      <div class="bg-white rounded-3xl w-full max-w-lg shadow-2xl border border-gray-100 overflow-hidden animate-scaleIn">
        
        <div class="px-6 py-4 border-b border-gray-100 flex items-center justify-between bg-[#f8faf9]">
          <div class="flex items-center gap-2">
            <UserPlus class="w-4 h-4 text-[#0067AC]" />
            <h3 class="font-extrabold text-sm text-gray-900">
              {{ editingUser ? l('Edit User Details', 'Ubah Data Pengguna') : l('Add New User', 'Tambah Pengguna Baru') }}
            </h3>
          </div>
          <button @click="showUserModal = false" class="text-gray-400 hover:text-gray-600 font-bold">&times;</button>
        </div>

        <form @submit.prevent="submitUserForm" class="p-5 space-y-4 text-xs">
          
          <!-- Hubungkan ke Master Karyawan -->
          <div>
            <label class="font-bold text-gray-700 block mb-1">{{ l('Link to Employee Master (Optional)', 'Hubungkan ke Data Master Karyawan (Opsional)') }}</label>
            <AppSearchableSelect
              v-model="userForm.karyawan_id"
              :options="karyawanSelectOptions"
              @change="onKaryawanSelectChange"
              :placeholder="l('Select from Registered Employees...', 'Pilih dari Karyawan Terdaftar...')"
              :search-placeholder="l('Search NIK, name, department...', 'Cari NIK, nama, departemen...')"
              input-class="bg-[#f4f6f5] rounded-xl px-3 py-2 border-gray-200"
            />
          </div>

          <!-- Nama Lengkap & Email -->
          <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <div>
              <label class="font-bold text-gray-700 block mb-1">{{ l('Full Name *', 'Nama Lengkap *') }}</label>
              <input
                v-model="userForm.name"
                type="text"
                required
                :placeholder="l('e.g. Budi Pratama', 'Contoh: Budi Pratama')"
                class="w-full bg-[#f4f6f5] rounded-xl px-3 py-2 border border-gray-200 focus:border-[#0067AC] focus:bg-white focus:outline-none"
              />
            </div>
            <div>
              <label class="font-bold text-gray-700 block mb-1">{{ l('Corporate Email *', 'Email Perusahaan *') }}</label>
              <input
                v-model="userForm.email"
                type="email"
                required
                :placeholder="l('name@bws.co.id', 'nama@bws.co.id')"
                class="w-full bg-[#f4f6f5] rounded-xl px-3 py-2 border border-gray-200 focus:border-[#0067AC] focus:bg-white focus:outline-none"
              />
            </div>
          </div>

          <!-- 3 Pengaturan Utama User: Portal Employee, Superapps, & Pilih Role / Rules -->
          <div class="p-3.5 rounded-2xl bg-[#F8FAFC] border border-gray-200 space-y-3">
            <div class="text-[11px] font-extrabold text-[#002855] uppercase tracking-wider">
              {{ l('Application Access & RBAC Role', 'Akses Aplikasi & Pilih Role / Rules') }}
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
              <label class="flex items-start gap-2.5 p-2.5 rounded-xl bg-white border cursor-pointer transition" :class="userForm.can_access_employee_portal ? 'border-emerald-300 ring-1 ring-emerald-200' : 'border-gray-200'">
                <input
                  v-model="userForm.can_access_employee_portal"
                  type="checkbox"
                  class="mt-0.5 w-4 h-4 rounded border-gray-300 text-emerald-600 focus:ring-emerald-500"
                />
                <div>
                  <span class="font-bold text-gray-900 block">{{ l('Portal Employee', 'Aplikasi Portal Employee') }}</span>
                  <span class="text-[10px] text-gray-500">{{ l('Self-service: Classes, Attendance, Certs, Claims', 'Akses mandiri peserta/karyawan') }}</span>
                </div>
              </label>

              <label class="flex items-start gap-2.5 p-2.5 rounded-xl bg-white border cursor-pointer transition" :class="userForm.can_access_superapp ? 'border-[#0067AC] ring-1 ring-blue-200' : 'border-gray-200'">
                <input
                  v-model="userForm.can_access_superapp"
                  type="checkbox"
                  class="mt-0.5 w-4 h-4 rounded border-gray-300 text-[#0067AC] focus:ring-[#0067AC]"
                />
                <div>
                  <span class="font-bold text-gray-900 block">{{ l('Superapps (LIS Admin)', 'Aplikasi Superapps (LIS Admin)') }}</span>
                  <span class="text-[10px] text-gray-500">{{ l('Operational L&D portal based on RBAC Role', 'Portal operasional sesuai Role RBAC') }}</span>
                </div>
              </label>
            </div>

            <div>
              <label class="font-bold text-gray-700 block mb-1">{{ l('Select Role / Rules (RBAC Level)', 'Pilih Role / Rules (Tingkat RBAC)') }}</label>
              <AppSearchableSelect
                v-model="userForm.level_id"
                :options="levelSelectOptions"
                :placeholder="l('Select Role & Authority Level...', 'Pilih Peran & Rules RBAC...')"
                :search-placeholder="l('Search RBAC role...', 'Cari role RBAC...')"
                input-class="bg-white rounded-xl px-3 py-2 border-gray-200 font-bold text-gray-800"
              />
            </div>
          </div>

          <!-- Departemen & Cabang -->
          <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <div>
              <label class="font-bold text-gray-700 block mb-1">{{ l('Department / Division', 'Departemen / Divisi') }}</label>
              <input
                v-model="userForm.department"
                type="text"
                :placeholder="l('e.g. HC Learning & Dev', 'Contoh: Pembelajaran & Pengembangan HC')"
                class="w-full bg-[#f4f6f5] rounded-xl px-3 py-2 border border-gray-200 focus:border-[#0067AC] focus:bg-white focus:outline-none"
              />
            </div>
            <div>
              <label class="font-bold text-gray-700 block mb-1">{{ l('Branch Office', 'Kantor Cabang') }}</label>
              <input
                v-model="userForm.branch"
                type="text"
                :placeholder="l('e.g. Sudirman Head Office', 'Contoh: Kantor Pusat Sudirman')"
                class="w-full bg-[#f4f6f5] rounded-xl px-3 py-2 border border-gray-200 focus:border-[#0067AC] focus:bg-white focus:outline-none"
              />
            </div>
          </div>

          <!-- Password & Status -->
          <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <div>
              <label class="font-bold text-gray-700 block mb-1">
                {{ l('Password', 'Kata Sandi') }} {{ editingUser ? l('(Leave blank to keep unchanged)', '(Kosongkan jika tidak diubah)') : '*' }}
              </label>
              <input
                v-model="userForm.password"
                type="password"
                :required="!editingUser"
                :placeholder="l('Default: password123', 'Bawaan: password123')"
                class="w-full bg-[#f4f6f5] rounded-xl px-3 py-2 border border-gray-200 focus:border-[#0067AC] focus:bg-white focus:outline-none"
              />
            </div>
            <div>
              <label class="font-bold text-gray-700 block mb-1">{{ l('Account Status', 'Status Akun') }}</label>
              <AppSearchableSelect
                v-model="userForm.is_active"
                :options="accountStatusOptions"
                :placeholder="l('Select status...', 'Pilih status...')"
                :search-placeholder="l('Search status...', 'Cari status...')"
                input-class="bg-[#f4f6f5] rounded-xl px-3 py-2 border-gray-200 font-semibold"
              />
            </div>
          </div>

          <!-- Footer Action Buttons -->
          <div class="pt-4 flex items-center justify-end gap-2 border-t border-gray-100">
            <button
              type="button"
              @click="showUserModal = false"
              class="px-4 py-2 rounded-full text-xs font-semibold bg-gray-100 hover:bg-gray-200 text-gray-700 transition"
            >
              {{ l('Cancel', 'Batal') }}
            </button>
            <button
              type="submit"
              :disabled="savingUser"
              class="bg-[#0067AC] hover:bg-[#00528c] text-white px-5 py-2 rounded-full text-xs font-bold transition flex items-center gap-1.5 shadow-xs disabled:opacity-50"
            >
              <RefreshCw v-if="savingUser" class="w-3.5 h-3.5 animate-spin" />
              <span>{{ editingUser ? l('Save Changes', 'Simpan Perubahan') : l('Register User', 'Daftarkan Pengguna') }}</span>
            </button>
          </div>

        </form>

      </div>
    </div>

    <!-- ============================================================= -->
    <!-- MODAL 2: KONFIRMASI HAPUS PENGGUNA (DELETE USER MODAL)        -->
    <!-- ============================================================= -->
    <div
      v-if="showDeleteUserModal && userToDelete"
      class="fixed inset-0 z-50 bg-black/40 backdrop-blur-xs flex items-center justify-center p-4"
    >
      <div class="bg-white rounded-3xl w-full max-w-md shadow-2xl border border-gray-100 overflow-hidden animate-scaleIn">
        
        <div class="p-6 text-center space-y-4">
          <div class="w-14 h-14 rounded-full bg-rose-50 text-rose-600 flex items-center justify-center mx-auto ring-8 ring-rose-50/50">
            <Trash2 class="w-7 h-7" />
          </div>

          <div class="space-y-1">
            <h3 class="text-base font-extrabold text-gray-900">{{ l('Delete User Account', 'Hapus Akun Pengguna') }}</h3>
            <p class="text-xs text-gray-500 leading-relaxed">
              {{ l('Are you sure you want to permanently delete this user account?', 'Apakah Anda yakin ingin menghapus akun pengguna berikut secara permanen?') }}
            </p>
          </div>

          <!-- User Details Card -->
          <div class="p-4 rounded-2xl bg-gray-50 border border-gray-100 text-left text-xs space-y-1.5">
            <div class="flex items-center justify-between">
              <span class="text-gray-400">{{ l('Name:', 'Nama:') }}</span>
              <span class="font-bold text-gray-800">{{ userToDelete.name }}</span>
            </div>
            <div class="flex items-center justify-between">
              <span class="text-gray-400">Email:</span>
              <span class="font-mono text-gray-700">{{ userToDelete.email }}</span>
            </div>
            <div class="flex items-center justify-between">
              <span class="text-gray-400">{{ l('Role:', 'Peran:') }}</span>
              <span class="font-bold text-[#0067AC]">{{ userToDelete.level?.level || userToDelete.role_name }}</span>
            </div>
          </div>

          <!-- Self Deletion Warning -->
          <div
            v-if="auth.user && auth.user.id === userToDelete.id"
            class="p-3 rounded-xl bg-amber-50 border border-amber-200 text-amber-800 text-xs text-left flex items-start gap-2"
          >
            <AlertCircle class="w-4 h-4 text-amber-600 shrink-0 mt-0.5" />
            <span>{{ l('You are currently signed in with this account. Banking security policy prohibits deleting your own active session account.', 'Akun ini sedang Anda gunakan untuk masuk ke sistem saat ini. Kebijakan keamanan perbankan melarang penghapusan akun aktif sendiri.') }}</span>
          </div>

          <!-- Actions -->
          <div class="pt-2 flex items-center justify-end gap-2">
            <button
              type="button"
              @click="showDeleteUserModal = false"
              class="px-4 py-2 rounded-full text-xs font-semibold bg-gray-100 hover:bg-gray-200 text-gray-700 transition"
            >
              {{ l('Cancel', 'Batal') }}
            </button>
            <button
              type="button"
              :disabled="deletingUser || (auth.user && auth.user.id === userToDelete.id)"
              @click="confirmDeleteUser"
              class="bg-rose-600 hover:bg-rose-700 text-white px-5 py-2 rounded-full text-xs font-bold transition flex items-center gap-1.5 shadow-xs disabled:opacity-40"
            >
              <RefreshCw v-if="deletingUser" class="w-3.5 h-3.5 animate-spin" />
              <span>{{ l('Delete User Account', 'Hapus Akun Pengguna') }}</span>
            </button>
          </div>
        </div>

      </div>
    </div>

    <!-- Employee Master now uses dedicated full-page form (EmployeeFormPage.vue) -->

    <!-- ============================================================= -->
    <!-- MODAL 4: KONFIRMASI HAPUS KARYAWAN (DELETE KARYAWAN MODAL)    -->
    <!-- ============================================================= -->
    <div
      v-if="showDeleteKaryawanModal && karyawanToDelete"
      class="fixed inset-0 z-50 bg-black/40 backdrop-blur-xs flex items-center justify-center p-4"
    >
      <div class="bg-white rounded-3xl w-full max-w-md shadow-2xl border border-gray-100 overflow-hidden animate-scaleIn">
        
        <div class="p-6 text-center space-y-4">
          <div class="w-14 h-14 rounded-full bg-rose-50 text-rose-600 flex items-center justify-center mx-auto ring-8 ring-rose-50/50">
            <Trash2 class="w-7 h-7" />
          </div>

          <div class="space-y-1">
            <h3 class="text-base font-extrabold text-gray-900">{{ l('Delete Employee Record', 'Hapus Data Karyawan') }}</h3>
            <p class="text-xs text-gray-500 leading-relaxed">
              {{ l('Are you sure you want to remove this employee from the master database?', 'Apakah Anda yakin ingin menghapus data karyawan ini dari basis data master?') }}
            </p>
          </div>

          <!-- Karyawan Details Card -->
          <div class="p-4 rounded-2xl bg-gray-50 border border-gray-100 text-left text-xs space-y-1.5">
            <div class="flex items-center justify-between">
              <span class="text-gray-400">NIK:</span>
              <span class="font-mono font-bold text-[#0067AC]">{{ karyawanToDelete.nik }}</span>
            </div>
            <div class="flex items-center justify-between">
              <span class="text-gray-400">{{ l('Name:', 'Nama:') }}</span>
              <span class="font-bold text-gray-800">{{ karyawanToDelete.nama }}</span>
            </div>
            <div class="flex items-center justify-between">
              <span class="text-gray-400">{{ l('Position:', 'Jabatan:') }}</span>
              <span class="text-gray-700">{{ karyawanToDelete.jabatan }}</span>
            </div>
            <div class="flex items-center justify-between">
              <span class="text-gray-400">{{ l('Branch:', 'Cabang:') }}</span>
              <span class="text-gray-700">{{ karyawanToDelete.kantor_cabang }}</span>
            </div>
          </div>

          <!-- Actions -->
          <div class="pt-2 flex items-center justify-end gap-2">
            <button
              type="button"
              @click="showDeleteKaryawanModal = false"
              class="px-4 py-2 rounded-full text-xs font-semibold bg-gray-100 hover:bg-gray-200 text-gray-700 transition"
            >
              {{ l('Cancel', 'Batal') }}
            </button>
            <button
              type="button"
              :disabled="deletingKaryawan"
              @click="confirmDeleteKaryawan"
              class="bg-rose-600 hover:bg-rose-700 text-white px-5 py-2 rounded-full text-xs font-bold transition flex items-center gap-1.5 shadow-xs disabled:opacity-40"
            >
              <RefreshCw v-if="deletingKaryawan" class="w-3.5 h-3.5 animate-spin" />
              <span>{{ l('Delete Employee', 'Hapus Karyawan') }}</span>
            </button>
          </div>
        </div>

      </div>
    </div>

    <!-- ============================================================= -->
    <!-- MODAL 5: CREATE / EDIT RBAC ROLE & RULES MATRIX               -->
    <!-- ============================================================= -->
    <div
      v-if="showLevelModal"
      class="fixed inset-0 z-50 bg-black/40 backdrop-blur-xs flex items-center justify-center p-4"
    >
      <div class="bg-white rounded-3xl w-full max-w-2xl shadow-2xl border border-gray-100 overflow-hidden max-h-[90vh] flex flex-col animate-scaleIn">
        <div class="px-6 py-4 bg-[#f8faf9] border-b border-gray-100 flex items-center justify-between shrink-0">
          <div class="flex items-center gap-2">
            <KeyRound class="w-4 h-4 text-[#0067AC]" />
            <h3 class="font-bold text-sm text-gray-900">
              {{ editingLevel ? l('Edit RBAC Role', 'Ubah Role RBAC') : l('Create New RBAC Role & Rules', 'Buat Role & Checklist Rules RBAC Baru') }}
            </h3>
          </div>
          <button type="button" @click="showLevelModal = false" class="text-gray-400 hover:text-gray-600 font-bold cursor-pointer">&times;</button>
        </div>

        <form @submit.prevent="submitLevelForm" class="p-5 space-y-4 text-xs overflow-y-auto flex-1">
          <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
            <div class="sm:col-span-2">
              <label class="font-bold text-gray-700 block mb-1">{{ l('Role / Rule Name *', 'Nama Role / Rules *') }}</label>
              <input
                v-model="levelForm.level"
                type="text"
                required
                :placeholder="l('e.g. L&D Finance Verifier', 'Mis. Verifikator Keuangan L&D')"
                class="w-full bg-[#f4f6f5] rounded-xl px-3 py-2 border border-gray-200 focus:border-[#0067AC] focus:bg-white focus:outline-none"
              />
            </div>
            <div>
              <label class="font-bold text-gray-700 block mb-1">{{ l('Short Code', 'Kode Singkat') }}</label>
              <input
                v-model="levelForm.role"
                type="text"
                :placeholder="l('e.g. FIN', 'Mis. FIN')"
                class="w-full bg-[#f4f6f5] rounded-xl px-3 py-2 border border-gray-200 font-mono uppercase focus:border-[#0067AC] focus:bg-white focus:outline-none"
              />
            </div>
          </div>

          <div>
            <label class="font-bold text-gray-700 block mb-1">{{ l('Description / Notes', 'Deskripsi / Keterangan') }}</label>
            <input
              v-model="levelForm.keterangan"
              type="text"
              :placeholder="l('Describe authorities granted by this role...', 'Jelaskan kewenangan yang melekat pada role ini...')"
              class="w-full bg-[#f4f6f5] rounded-xl px-3 py-2 border border-gray-200 focus:border-[#0067AC] focus:bg-white focus:outline-none"
            />
          </div>

          <label class="flex items-center gap-2.5 p-3 rounded-xl bg-amber-50/70 border border-amber-200 cursor-pointer">
            <input v-model="levelForm.is_admin" type="checkbox" class="w-4 h-4 rounded border-gray-300 text-[#0067AC]" />
            <div>
              <span class="font-bold text-amber-900 block">{{ l('Full Administrator Access (Bypass Checklist)', 'Akses Administrator Penuh (Bypass Matrix)') }}</span>
              <span class="text-[10px] text-amber-700">{{ l('Enable only for top Super Admin roles.', 'Aktifkan hanya untuk Super Admin penuh.') }}</span>
            </div>
          </label>

          <!-- Checklist Rules on Create -->
          <div v-if="!editingLevel && !levelForm.is_admin" class="space-y-2">
            <div class="font-bold text-gray-700">{{ l('Checklist Access Rules for This Role:', 'Ceklist Rules Hak Akses untuk Role ini:') }}</div>
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-2 max-h-64 overflow-y-auto p-1">
              <div v-for="mod in permissionModules" :key="mod.code" class="p-3 rounded-2xl bg-[#F8FAFC] border border-gray-200 space-y-1.5">
                <p class="font-extrabold text-[11px] text-[#002855] border-b border-gray-200 pb-1">{{ mod.name }}</p>
                <label
                  v-for="perm in mod.permissions"
                  :key="perm.key"
                  class="flex items-start gap-2 py-0.5 cursor-pointer"
                >
                  <input
                    type="checkbox"
                    :checked="levelForm.controller_keys.includes(perm.key)"
                    @change="toggleLevelFormPermission(perm.key)"
                    class="mt-0.5 w-3.5 h-3.5 rounded border-gray-300 text-[#0067AC]"
                  />
                  <span class="text-[11px] text-gray-700 leading-tight">{{ perm.name }}</span>
                </label>
              </div>
            </div>
          </div>

          <div class="pt-4 flex items-center justify-end gap-2 border-t border-gray-100 shrink-0">
            <button type="button" @click="showLevelModal = false" class="px-4 py-2 rounded-full text-xs font-semibold bg-gray-100 hover:bg-gray-200 text-gray-700 cursor-pointer">
              {{ l('Cancel', 'Batal') }}
            </button>
            <button type="submit" :disabled="savingLevel" class="bg-[#0067AC] hover:bg-[#00528c] text-white px-5 py-2 rounded-full text-xs font-bold flex items-center gap-1.5 cursor-pointer disabled:opacity-50">
              <RefreshCw v-if="savingLevel" class="w-3.5 h-3.5 animate-spin" />
              <span>{{ editingLevel ? l('Save Changes', 'Simpan Perubahan') : l('Create Role & Rules', 'Simpan Role & Rules') }}</span>
            </button>
          </div>
        </form>
      </div>
    </div>

    <!-- ============================================================= -->
    <!-- MODAL 5B: IMPORT GUIDE & UPLOAD NOTICE + LOADER               -->
    <!-- ============================================================= -->
    <div
      v-if="showKaryawanImportGuideModal"
      class="fixed inset-0 z-50 bg-black/50 backdrop-blur-xs flex items-center justify-center p-4"
    >
      <div class="bg-white rounded-3xl w-full max-w-xl shadow-2xl border border-gray-100 overflow-hidden animate-scaleIn">
        <div class="px-6 py-4 bg-[#f8faf9] border-b border-gray-100 flex items-center justify-between">
          <div class="flex items-center gap-2.5">
            <div class="w-9 h-9 rounded-2xl bg-[#EBF4FC] text-[#0067AC] flex items-center justify-center">
              <FileSpreadsheet class="w-5 h-5" />
            </div>
            <div>
              <h3 class="font-extrabold text-sm text-gray-900">
                {{ l('Import Employee Master Data (.xlsx / .xls)', 'Import Data Master Karyawan (.xlsx / .xls)') }}
              </h3>
              <p class="text-[11px] text-gray-500">
                {{ l('BWS Official Client Format & Smart NIK Deduplication', 'Format Resmi Client BWS & Sinkronisasi Otomatis Akun User') }}
              </p>
            </div>
          </div>
          <button type="button" :disabled="importKaryawanLoading" @click="showKaryawanImportGuideModal = false" class="text-gray-400 hover:text-gray-600 font-bold text-lg cursor-pointer disabled:opacity-40">&times;</button>
        </div>

        <div class="p-6 space-y-4 text-xs">
          <!-- Rules Notice Box -->
          <div class="p-4 rounded-2xl bg-[#EBF4FC]/70 border border-blue-200 space-y-2">
            <p class="font-extrabold text-[#002855] flex items-center gap-1.5">
              <AlertCircle class="w-4 h-4 text-[#0067AC] shrink-0" />
              <span>{{ l('Important Import Rules:', 'Ketentuan & Aturan Import Excel:') }}</span>
            </p>
            <ul class="space-y-1.5 text-[11px] text-gray-700 list-disc pl-4 leading-relaxed">
              <li>
                <strong>{{ l('Official Column Format:', 'Format Kolom Resmi:') }}</strong>
                <span class="font-mono text-[#002855]">Employee ID, Name, Email, Jabatan, Divisi, Direktorat, Unit, Grade, Gender, Status Kekaryawannan, Join Date</span>
              </li>
              <li>
                <strong>{{ l('Existing NIK = Update (Zero Duplicates):', 'Employee ID (NIK) Eksisting = Update Otomatis:') }}</strong>
                {{ l('Rows with an existing NIK update the existing employee & user record instead of creating duplicates.', 'Jika NIK sudah terdaftar di database, data akan diperbarui (UPDATE) tanpa membuat duplikasi.') }}
              </li>
              <li>
                <strong>{{ l('Missing Employees = Auto-Disable:', 'Karyawan Tidak Ada di Excel = Disable:') }}</strong>
                {{ l('You can preview which records will be added, updated, or marked Disabled before confirming.', 'Sebelum data disimpan, Anda akan melihat ringkasan Preview data baru, update, maupun akun yang di-disable.') }}
              </li>
            </ul>
          </div>

          <!-- Progress Loader while Reading / Validating -->
          <div v-if="importProgress.active" class="p-4 rounded-2xl bg-slate-50 border border-blue-200 space-y-2.5">
            <div class="flex items-center justify-between">
              <div class="flex items-center gap-2">
                <RefreshCw class="w-4 h-4 text-[#0067AC] animate-spin shrink-0" />
                <span class="font-extrabold text-gray-900">{{ importProgress.title }}</span>
              </div>
              <span class="font-mono font-extrabold text-[#0067AC]">{{ importProgress.pct }}%</span>
            </div>
            <div class="w-full h-2.5 rounded-full bg-gray-200 overflow-hidden">
              <div
                class="h-full rounded-full bg-gradient-to-r from-[#0067AC] via-[#00A0E9] to-emerald-500 transition-all duration-300"
                :style="{ width: `${importProgress.pct}%` }"
              ></div>
            </div>
            <p class="text-[11px] text-gray-500">{{ importProgress.subtitle }}</p>
          </div>

          <!-- Upload Dropzone Trigger -->
          <div v-else class="border-2 border-dashed border-blue-200 hover:border-[#0067AC] bg-[#f8faf9] hover:bg-[#EBF4FC]/40 rounded-2xl p-6 text-center space-y-3 transition">
            <div class="w-12 h-12 rounded-2xl bg-white border border-blue-100 text-[#0067AC] flex items-center justify-center mx-auto shadow-2xs">
              <Upload class="w-6 h-6" />
            </div>
            <div>
              <p class="font-extrabold text-gray-900">{{ l('Select Employee Master Excel File', 'Pilih File Excel Database Karyawan') }}</p>
              <p class="text-[11px] text-gray-500 mt-0.5">{{ l('Supports .xlsx / .xls files (e.g. Database Karyawan.xlsx)', 'Mendukung format .xlsx atau .xls (contoh: Database Karyawan.xlsx)') }}</p>
            </div>
            <div class="flex flex-wrap items-center justify-center gap-2 pt-1">
              <button
                type="button"
                @click="triggerKaryawanImport"
                class="bg-[#0067AC] hover:bg-[#00528c] text-white px-5 py-2.5 rounded-full text-xs font-bold flex items-center gap-1.5 shadow-sm cursor-pointer"
              >
                <Upload class="w-3.5 h-3.5" />
                <span>{{ l('Choose Excel File & Preview', 'Pilih File Excel & Preview') }}</span>
              </button>
              <button
                type="button"
                @click="exportKaryawanExcel(true)"
                class="bg-white hover:bg-gray-100 text-gray-700 border border-gray-200 px-4 py-2.5 rounded-full text-xs font-bold flex items-center gap-1.5 cursor-pointer"
              >
                <Download class="w-3.5 h-3.5" />
                <span>{{ l('Download Template .xlsx', 'Unduh Template .xlsx') }}</span>
              </button>
            </div>
          </div>
        </div>

        <div class="px-6 py-3.5 bg-[#f8faf9] border-t border-gray-100 flex items-center justify-end">
          <button
            type="button"
            :disabled="importKaryawanLoading"
            @click="showKaryawanImportGuideModal = false"
            class="px-4 py-2 rounded-full text-xs font-semibold bg-gray-200 hover:bg-gray-300 text-gray-700 cursor-pointer disabled:opacity-40"
          >
            {{ l('Close', 'Tutup') }}
          </button>
        </div>
      </div>
    </div>

    <!-- ============================================================= -->
    <!-- MODAL 6: IMPORT EXCEL PREVIEW (EMPLOYEE MASTER & USER SYNC)   -->
    <!-- ============================================================= -->
    <div
      v-if="showKaryawanImportModal && karyawanImportPreview"
      class="fixed inset-0 z-50 bg-black/50 backdrop-blur-xs flex items-center justify-center p-4"
    >
      <div class="bg-white rounded-3xl w-full max-w-5xl shadow-2xl border border-gray-100 overflow-hidden max-h-[90vh] flex flex-col animate-scaleIn">
        <div class="px-6 py-4 bg-[#f8faf9] border-b border-gray-100 flex items-center justify-between shrink-0">
          <div class="flex items-center gap-2.5">
            <FileSpreadsheet class="w-5 h-5 text-[#0067AC]" />
            <div>
              <h3 class="font-extrabold text-sm text-gray-900">
                {{ l('Preview Employee Master Excel Import & User Sync', 'Preview Import Excel Master Karyawan & Sinkronisasi User') }}
              </h3>
              <p class="text-[11px] text-gray-500">
                {{ l('Review additions, updates, and missing employees/users that will be marked Disabled.', 'Periksa data baru, pembaruan, serta karyawan/user yang tidak terdaftar agar otomatis di-Disable.') }}
              </p>
            </div>
          </div>
          <button type="button" @click="showKaryawanImportModal = false" class="text-gray-400 hover:text-gray-600 font-bold text-lg cursor-pointer">&times;</button>
        </div>

        <div class="p-5 overflow-y-auto flex-1 space-y-4 text-xs">
          <!-- Summary Strip -->
          <div class="grid grid-cols-2 sm:grid-cols-5 gap-3">
            <div class="p-3 rounded-2xl bg-[#EBF4FC] border border-blue-200">
              <span class="text-[10px] font-bold uppercase text-[#0067AC]">{{ l('New Employees', 'Karyawan Baru') }}</span>
              <p class="text-xl font-extrabold text-[#002855]">{{ karyawanImportPreview.summary?.create_count || 0 }}</p>
            </div>
            <div class="p-3 rounded-2xl bg-emerald-50 border border-emerald-200">
              <span class="text-[10px] font-bold uppercase text-emerald-700">{{ l('Updated / Restored', 'Diperbarui / Pulih') }}</span>
              <p class="text-xl font-extrabold text-emerald-800">{{ (karyawanImportPreview.summary?.update_count || 0) + (karyawanImportPreview.summary?.restore_count || 0) }}</p>
            </div>
            <div class="p-3 rounded-2xl bg-rose-50 border border-rose-200">
              <span class="text-[10px] font-bold uppercase text-rose-700">{{ l('Missing -> Disable', 'Tidak Ada -> Disable') }}</span>
              <p class="text-xl font-extrabold text-rose-800">{{ karyawanImportPreview.summary?.to_disable_user_count || 0 }}</p>
            </div>
            <div class="p-3 rounded-2xl bg-amber-50 border border-amber-200">
              <span class="text-[10px] font-bold uppercase text-amber-700">{{ l('Invalid Rows', 'Baris Invalid') }}</span>
              <p class="text-xl font-extrabold text-amber-800">{{ karyawanImportPreview.summary?.invalid_count || 0 }}</p>
            </div>
            <div class="p-3 rounded-2xl bg-gray-50 border border-gray-200">
              <span class="text-[10px] font-bold uppercase text-gray-500">{{ l('Total Excel Rows', 'Total Baris Excel') }}</span>
              <p class="text-xl font-extrabold text-gray-900">{{ karyawanImportPreview.summary?.total_rows || 0 }}</p>
            </div>
          </div>

          <!-- Toggle Disable Missing -->
          <label class="flex items-start gap-3 p-3.5 rounded-2xl border cursor-pointer transition"
            :class="disableMissingOnImport ? 'bg-rose-50/70 border-rose-200' : 'bg-gray-50 border-gray-200'"
          >
            <input
              v-model="disableMissingOnImport"
              @change="runKaryawanImportPreview"
              type="checkbox"
              class="mt-0.5 w-4 h-4 rounded border-gray-300 text-rose-600 focus:ring-rose-500"
            />
            <div>
              <span class="font-extrabold text-gray-900 block">
                {{ l('Mark missing Employees & orphan Users as Disabled (Nonaktif)', 'Tandai Disabled (Nonaktif) karyawan & akun user yang sudah tidak ada di file Excel') }}
              </span>
              <span class="text-[11px] text-gray-600">
                {{ l('Any active employee missing from this Excel (and any active user whose employee record no longer exists, excluding Super Admin) will be marked Disabled instead of active.', 'Karyawan yang sudah tidak ada di Excel ini serta akun User yang data karyawannya tidak exist lagi (kecuali Super Admin) akan otomatis ditandai Disabled.') }}
              </span>
            </div>
          </label>

          <!-- Missing / Orphan Users To Be Disabled Warning -->
          <div
            v-if="disableMissingOnImport && ((karyawanImportPreview.missing_employees?.length || 0) + (karyawanImportPreview.orphan_users?.length || 0) > 0)"
            class="p-4 rounded-2xl bg-rose-50 border border-rose-200 space-y-2"
          >
            <div class="flex items-center gap-2 font-extrabold text-rose-800">
              <AlertTriangle class="w-4 h-4 text-rose-600 shrink-0" />
              <span>
                {{
                  l(
                    `${karyawanImportPreview.missing_employees?.length || 0} missing employee(s) & ${karyawanImportPreview.orphan_users?.length || 0} orphan user account(s) will be marked DISABLED:`,
                    `${karyawanImportPreview.missing_employees?.length || 0} karyawan tidak ada di Excel & ${karyawanImportPreview.orphan_users?.length || 0} akun user tanpa karyawan aktif akan ditandai DISABLED:`
                  )
                }}
              </span>
            </div>
            <div class="flex flex-wrap gap-1.5 max-h-28 overflow-y-auto">
              <span
                v-for="me in karyawanImportPreview.missing_employees"
                :key="'m-' + me.karyawan_id"
                class="px-2.5 py-1 rounded-full bg-white border border-rose-200 text-rose-800 text-[11px] font-semibold"
              >
                {{ me.nik }} — {{ me.nama }}
              </span>
              <span
                v-for="ou in karyawanImportPreview.orphan_users"
                :key="'o-' + ou.id"
                class="px-2.5 py-1 rounded-full bg-white border border-rose-300 text-rose-900 text-[11px] font-semibold"
              >
                User #{{ ou.id }} ({{ ou.name }} • {{ ou.email }})
              </span>
            </div>
          </div>

          <!-- Excel Rows Preview Table -->
          <div class="overflow-x-auto rounded-2xl border border-gray-200 max-h-72">
            <table class="w-full text-left text-[11px]">
              <thead class="bg-[#f8faf9] text-gray-600 font-bold uppercase border-b border-gray-200 sticky top-0">
                <tr>
                  <th class="px-3 py-2">Row</th>
                  <th class="px-3 py-2">Action</th>
                  <th class="px-3 py-2">Employee ID</th>
                  <th class="px-3 py-2">Name</th>
                  <th class="px-3 py-2">Email</th>
                  <th class="px-3 py-2">Jabatan &amp; Divisi</th>
                  <th class="px-3 py-2">Direktorat / Unit</th>
                  <th class="px-3 py-2">Grade / Gender</th>
                  <th class="px-3 py-2">Status / Join Date</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-gray-100">
                <tr v-for="r in karyawanImportPreview.rows_preview" :key="r.row_no" class="hover:bg-blue-50/30">
                  <td class="px-3 py-2 font-mono text-gray-500">{{ r.row_no }}</td>
                  <td class="px-3 py-2">
                    <span
                      class="px-2 py-0.5 rounded-full font-extrabold text-[10px]"
                      :class="r.action === 'CREATE' ? 'bg-blue-100 text-[#0067AC]' : r.action === 'UPDATE' ? 'bg-emerald-100 text-emerald-700' : r.action === 'RESTORE' ? 'bg-indigo-100 text-indigo-700' : 'bg-rose-100 text-rose-700'"
                    >
                      {{ r.action }}
                    </span>
                  </td>
                  <td class="px-3 py-2 font-mono font-bold text-gray-800">{{ r.nik || '-' }}</td>
                  <td class="px-3 py-2 font-bold text-gray-900">{{ r.nama || '-' }}</td>
                  <td class="px-3 py-2 font-mono text-gray-600">{{ r.email || '-' }}</td>
                  <td class="px-3 py-2 text-gray-700">{{ r.jabatan }}<span class="block text-[10px] text-gray-400">{{ r.departemen }}</span></td>
                  <td class="px-3 py-2 text-gray-700">{{ r.direktorat || '-' }}<span class="block text-[10px] text-gray-400">{{ r.unit || r.kantor_cabang }}</span></td>
                  <td class="px-3 py-2 font-mono text-gray-700">{{ r.golongan || '-' }} • {{ r.jk }}</td>
                  <td class="px-3 py-2 font-bold">{{ r.st_kerja === 'AKTIF' ? 'Tetap' : r.st_kerja }}<span class="block text-[10px] font-mono font-normal text-gray-400">{{ r.tgl_masuk || '-' }}</span></td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>

        <div class="px-6 py-4 bg-[#f8faf9] border-t border-gray-100 space-y-3 shrink-0">
          <!-- Animated Commit Loader Progress Bar -->
          <div v-if="importProgress.active" class="p-3.5 rounded-2xl bg-white border border-blue-200 space-y-2 shadow-2xs">
            <div class="flex items-center justify-between text-xs">
              <div class="flex items-center gap-2">
                <RefreshCw class="w-4 h-4 text-[#0067AC] animate-spin shrink-0" />
                <span class="font-extrabold text-gray-900">{{ importProgress.title }}</span>
              </div>
              <span class="font-mono font-extrabold text-[#0067AC]">{{ importProgress.pct }}%</span>
            </div>
            <div class="w-full h-2.5 rounded-full bg-gray-100 overflow-hidden">
              <div
                class="h-full rounded-full bg-gradient-to-r from-[#0067AC] via-[#00A0E9] to-emerald-500 transition-all duration-300"
                :style="{ width: `${importProgress.pct}%` }"
              ></div>
            </div>
            <p class="text-[11px] text-gray-500">{{ importProgress.subtitle }}</p>
          </div>

          <div class="flex items-center justify-between gap-2">
            <span class="text-[11px] text-gray-500 font-medium">
              {{ l('Existing NIKs are automatically updated without creating duplicates.', 'NIK yang sudah eksisting otomatis melakukan UPDATE (anti-duplikasi).') }}
            </span>
            <div class="flex items-center gap-2">
              <button
                type="button"
                :disabled="committingKaryawanImport"
                @click="showKaryawanImportModal = false"
                class="px-4 py-2 rounded-full text-xs font-semibold bg-gray-200 hover:bg-gray-300 text-gray-700 cursor-pointer disabled:opacity-40"
              >
                {{ l('Cancel', 'Batal') }}
              </button>
              <button
                type="button"
                @click="commitKaryawanImport"
                :disabled="committingKaryawanImport || ((karyawanImportPreview.summary?.create_count || 0) + (karyawanImportPreview.summary?.update_count || 0) + (karyawanImportPreview.summary?.restore_count || 0) === 0)"
                class="bg-[#0067AC] hover:bg-[#00528c] text-white px-5 py-2 rounded-full text-xs font-bold flex items-center gap-1.5 shadow-xs disabled:opacity-50 cursor-pointer"
              >
                <RefreshCw v-if="committingKaryawanImport" class="w-3.5 h-3.5 animate-spin" />
                <CheckCircle2 v-else class="w-3.5 h-3.5" />
                <span>{{ committingKaryawanImport ? l('Processing Import...', 'Memproses Import...') : l('Confirm & Process Import', 'Konfirmasi & Proses Import') }}</span>
              </button>
            </div>
          </div>
        </div>
      </div>
    </div>

    <AuditTrailPanel entity-types="User,UserLevel,Karyawan" />

  </div>
</template>

<style scoped>
@keyframes scaleIn {
  from { opacity: 0; transform: scale(0.96); }
  to { opacity: 1; transform: scale(1); }
}
.animate-scaleIn {
  animation: scaleIn 0.18s cubic-bezier(0.16, 1, 0.3, 1) forwards;
}
</style>