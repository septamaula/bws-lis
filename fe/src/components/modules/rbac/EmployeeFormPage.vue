<script setup>
import { ref, watch, computed } from 'vue'
import apiClient from '@/api/client'
import { useI18n } from '@/i18n'
import { useConfirm } from '@/composables/useConfirm'
import {
  ArrowLeft,
  BadgeCheck,
  Building,
  CreditCard,
  KeyRound,
  Lock,
  Mail,
  RefreshCw,
  Save,
  ShieldCheck,
  Smartphone,
  UserCheck
} from 'lucide-vue-next'

const { l } = useI18n()
const { confirmAction } = useConfirm()

const props = defineProps({
  editingKaryawan: { type: Object, default: null },
  levels: { type: Array, default: () => [] },
  jkOptions: { type: Array, default: () => [] },
  employeeStKerjaOptions: { type: Array, default: () => [] },
  levelSelectOptions: { type: Array, default: () => [] }
})

const emit = defineEmits(['saved', 'cancel'])

const saving = ref(false)
const errorMsg = ref('')

const form = ref({
  nik: '',
  nama: '',
  nama_panggilan: '',
  jk: 'L',
  email: '',
  hp: '+62 811-',
  departemen: 'Divisi Learning & Development',
  direktorat: 'Kepatuhan',
  unit: 'Learning & Development',
  jabatan: 'Staff Diklat',
  kantor_cabang: 'Kantor Pusat Sudirman',
  golongan: 'B',
  st_kerja: 'AKTIF',
  tgl_masuk: new Date().toISOString().split('T')[0],
  target_jam_pelatihan: 20,
  bank_name: '',
  account_number: '',
  account_name: '',
  can_access_employee_portal: true,
  can_access_superapp: false,
  level_id: null,
  password: ''
})

function hydrateForm() {
  errorMsg.value = ''
  const empLevel = props.levels.find((lv) => lv.level === 'Employee / Participant')
  const k = props.editingKaryawan
  if (k) {
    form.value = {
      nik: k.nik || '',
      nama: k.nama || '',
      nama_panggilan: k.nama_panggilan || '',
      jk: k.jk || 'L',
      email: k.email || '',
      hp: k.hp || '',
      departemen: k.departemen || '',
      direktorat: k.direktorat || '',
      unit: k.unit || k.kantor_cabang || '',
      jabatan: k.jabatan || '',
      kantor_cabang: k.kantor_cabang || k.unit || 'Kantor Pusat Sudirman',
      golongan: k.golongan || 'Officer',
      st_kerja: k.st_kerja || 'AKTIF',
      tgl_masuk: k.tgl_masuk ? String(k.tgl_masuk).split('T')[0] : new Date().toISOString().split('T')[0],
      target_jam_pelatihan: k.target_jam_pelatihan || 20,
      bank_name: k.bank_name || '',
      account_number: k.account_number || '',
      account_name: k.account_name || '',
      can_access_employee_portal: k.user ? Boolean(k.user.can_access_employee_portal ?? true) : true,
      can_access_superapp: k.user ? Boolean(k.user.can_access_superapp) : false,
      level_id: k.user?.level_id || empLevel?.level_id || props.levels[0]?.level_id || null,
      password: ''
    }
  } else {
    form.value = {
      nik: '0' + Math.floor(1000000 + Math.random() * 8999999),
      nama: '',
      nama_panggilan: '',
      jk: 'L',
      email: '',
      hp: '+62 811-',
      departemen: 'Divisi Learning & Development',
      direktorat: 'Kepatuhan',
      unit: 'Learning & Development',
      jabatan: '',
      kantor_cabang: 'Learning & Development',
      golongan: 'B',
      st_kerja: 'AKTIF',
      tgl_masuk: new Date().toISOString().split('T')[0],
      target_jam_pelatihan: 20,
      bank_name: '',
      account_number: '',
      account_name: '',
      can_access_employee_portal: true,
      can_access_superapp: false,
      level_id: empLevel?.level_id || props.levels[0]?.level_id || null,
      password: ''
    }
  }
}

watch(() => props.editingKaryawan, hydrateForm, { immediate: true })

const selectedRoleSummary = computed(() => {
  const found = props.levels.find((lv) => lv.level_id === form.value.level_id)
  return found || null
})

async function handleSubmit() {
  const ok = await confirmAction({
    title: props.editingKaryawan
      ? l('Update Employee & Sync User?', 'Perbarui Karyawan & Akun User?')
      : l('Save New Employee & Connect User?', 'Simpan Karyawan & Hubungkan Akun User?'),
    message: l(
      'Employee master data will be saved and automatically connected to the matching user login account with these portal permissions.',
      'Data master karyawan akan disimpan dan otomatis terhubung ke akun login user dengan pengaturan akses portal ini.'
    ),
    confirmText: l('Yes, Save', 'Ya, Simpan'),
    variant: 'primary'
  })
  if (!ok) return

  saving.value = true
  errorMsg.value = ''
  try {
    const payload = {
      ...form.value,
      kantor_cabang: form.value.unit || form.value.kantor_cabang || 'Kantor Pusat Sudirman'
    }
    if (!payload.password) {
      delete payload.password
    }

    if (props.editingKaryawan) {
      await apiClient.put(`/karyawan/${props.editingKaryawan.karyawan_id}`, payload)
      emit('saved', l('Employee record & connected user account updated successfully.', 'Data karyawan dan akun user terhubung berhasil diperbarui.'))
    } else {
      await apiClient.post('/karyawan', payload)
      emit('saved', l('New employee added and automatically connected to user account.', 'Karyawan baru berhasil ditambahkan dan otomatis terhubung ke akun user.'))
    }
  } catch (err) {
    errorMsg.value = err.response?.data?.message || l('Failed to save employee data.', 'Gagal menyimpan data karyawan.')
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <div class="space-y-5">
    <!-- Top Header & Back Navigation -->
    <div class="bg-white rounded-3xl p-5 border border-gray-100 shadow-sm flex flex-col sm:flex-row sm:items-center justify-between gap-4">
      <div class="flex items-center gap-3">
        <button
          type="button"
          @click="emit('cancel')"
          class="w-9 h-9 rounded-full bg-[#f4f6f5] hover:bg-gray-200 text-gray-700 flex items-center justify-center transition cursor-pointer shrink-0"
          :title="l('Back to Employee Master', 'Kembali ke Master Karyawan')"
        >
          <ArrowLeft class="w-4 h-4" />
        </button>
        <div>
          <div class="flex items-center gap-2 flex-wrap">
            <h2 class="text-base sm:text-lg font-extrabold text-gray-900">
              {{ editingKaryawan ? l('Edit Employee Master Data', 'Ubah Data Master Karyawan') : l('Add New BWS Employee', 'Tambah Karyawan Baru BWS') }}
            </h2>
            <span class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-[10px] font-bold bg-[#EBF4FC] text-[#0067AC] border border-blue-200">
              <UserCheck class="w-3 h-3" />
              {{ l('Auto-Connected to User', 'Otomatis Terhubung ke User') }}
            </span>
          </div>
          <p class="text-xs text-gray-500 mt-0.5">
            {{
              editingKaryawan
                ? `${editingKaryawan.nik} • ${editingKaryawan.nama}`
                : l('Create employee master record and provision unified login account automatically.', 'Isi data master karyawan sekaligus sinkronisasi otomatis ke akun login user.')
            }}
          </p>
        </div>
      </div>

      <button
        type="button"
        @click="emit('cancel')"
        class="px-4 py-2 rounded-full text-xs font-semibold bg-gray-100 hover:bg-gray-200 text-gray-700 transition self-start sm:self-auto cursor-pointer"
      >
        {{ l('Back to List', 'Kembali ke Daftar') }}
      </button>
    </div>

    <!-- Error Banner -->
    <div v-if="errorMsg" class="p-4 rounded-2xl bg-rose-50 border border-rose-200 text-rose-700 text-xs font-semibold">
      {{ errorMsg }}
    </div>

    <!-- Connected User Info Banner -->
    <div class="rounded-2xl p-4 border flex flex-col sm:flex-row sm:items-center justify-between gap-3"
      :class="editingKaryawan?.user ? 'bg-emerald-50/70 border-emerald-200' : 'bg-sky-50/70 border-sky-200'"
    >
      <div class="flex items-start gap-3">
        <div class="w-9 h-9 rounded-xl flex items-center justify-center shrink-0"
          :class="editingKaryawan?.user ? 'bg-emerald-100 text-emerald-700' : 'bg-sky-100 text-[#0067AC]'"
        >
          <UserCheck class="w-4 h-4" />
        </div>
        <div class="text-xs">
          <p class="font-extrabold text-gray-900">
            {{
              editingKaryawan?.user
                ? l(`Connected User Account: ${editingKaryawan.user.email}`, `Terhubung Otomatis ke Akun User: ${editingKaryawan.user.email}`)
                : l('Automatic User Account Connection Enabled', 'Koneksi Otomatis Akun User Aktif')
            }}
          </p>
          <p class="text-[11px] text-gray-600 mt-0.5">
            {{
              editingKaryawan?.user
                ? l('Updates to Name, Email, Department, Branch, Status, Portal Access, or RBAC Role here sync immediately to this User.', 'Perubahan Nama, Email, Departemen, Cabang, Status, Akses Portal, dan Role RBAC akan langsung tersinkron ke akun user ini.')
                : l('Saving this form automatically matches any User with the same Email/NIK/Name or provisions a new login account (default password: password123).', 'Menyimpan form ini akan otomatis mencocokkan akun User yang Email/NIK/Namanya sama, atau membuat akun baru (kata sandi bawaan: password123).')
            }}
          </p>
        </div>
      </div>
      <div v-if="editingKaryawan?.user" class="flex items-center gap-1.5 shrink-0">
        <span class="px-2.5 py-1 rounded-full text-[10px] font-bold bg-white border border-emerald-200 text-emerald-700">
          User ID #{{ editingKaryawan.user.id }}
        </span>
      </div>
    </div>

    <!-- Full-Page Form Grid -->
    <form @submit.prevent="handleSubmit" class="grid grid-cols-1 lg:grid-cols-3 gap-5 text-xs">
      <!-- Left 2 Columns: Identity + Employment + Bank -->
      <div class="lg:col-span-2 space-y-5">
        <!-- Section 1: Identity & Employment -->
        <div class="bg-white rounded-3xl p-6 border border-gray-100 shadow-sm space-y-4">
          <div class="flex items-center gap-2 pb-3 border-b border-gray-100">
            <BadgeCheck class="w-4 h-4 text-[#0067AC]" />
            <h3 class="font-extrabold text-sm text-gray-900">{{ l('Employee Identity & Placement', 'Identitas & Penempatan Karyawan') }}</h3>
          </div>

          <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <div>
              <label class="font-bold text-gray-700 block mb-1">{{ l('Employee ID (NIK) *', 'Employee ID (NIK) *') }}</label>
              <input
                v-model="form.nik"
                type="text"
                required
                :placeholder="l('e.g. 03090883', 'Contoh: 03090883')"
                class="w-full bg-[#f4f6f5] rounded-xl px-3.5 py-2.5 border border-gray-200 focus:border-[#0067AC] focus:bg-white focus:outline-none font-mono"
              />
            </div>
            <div>
              <label class="font-bold text-gray-700 block mb-1">{{ l('Name (Full Name) *', 'Name (Nama Lengkap) *') }}</label>
              <input
                v-model="form.nama"
                type="text"
                required
                :placeholder="l('e.g. Rachma Annisanty Taher', 'Contoh: Rachma Annisanty Taher')"
                class="w-full bg-[#f4f6f5] rounded-xl px-3.5 py-2.5 border border-gray-200 focus:border-[#0067AC] focus:bg-white focus:outline-none"
              />
            </div>

            <div>
              <label class="font-bold text-gray-700 block mb-1">{{ l('Corporate Email *', 'Email *') }}</label>
              <div class="relative">
                <Mail class="w-3.5 h-3.5 text-gray-400 absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none" />
                <input
                  v-model="form.email"
                  type="email"
                  required
                  placeholder="nama@bankwoorisaudara.com"
                  class="w-full bg-[#f4f6f5] rounded-xl pl-9 pr-3.5 py-2.5 border border-gray-200 focus:border-[#0067AC] focus:bg-white focus:outline-none"
                />
              </div>
            </div>
            <div>
              <label class="font-bold text-gray-700 block mb-1">{{ l('Jabatan (Job Title) *', 'Jabatan *') }}</label>
              <input
                v-model="form.jabatan"
                type="text"
                required
                :placeholder="l('e.g. Kepala Divisi Learning & Development', 'Contoh: Kepala Divisi Learning & Development')"
                class="w-full bg-[#f4f6f5] rounded-xl px-3.5 py-2.5 border border-gray-200 focus:border-[#0067AC] focus:bg-white focus:outline-none"
              />
            </div>

            <div>
              <label class="font-bold text-gray-700 block mb-1">{{ l('Divisi (Division) *', 'Divisi *') }}</label>
              <input
                v-model="form.departemen"
                type="text"
                required
                :placeholder="l('e.g. Divisi Learning & Development', 'Contoh: Divisi Learning & Development')"
                class="w-full bg-[#f4f6f5] rounded-xl px-3.5 py-2.5 border border-gray-200 focus:border-[#0067AC] focus:bg-white focus:outline-none"
              />
            </div>
            <div>
              <label class="font-bold text-gray-700 block mb-1">{{ l('Direktorat (Directorate)', 'Direktorat') }}</label>
              <input
                v-model="form.direktorat"
                type="text"
                :placeholder="l('e.g. Kepatuhan', 'Contoh: Kepatuhan')"
                class="w-full bg-[#f4f6f5] rounded-xl px-3.5 py-2.5 border border-gray-200 focus:border-[#0067AC] focus:bg-white focus:outline-none"
              />
            </div>

            <div>
              <label class="font-bold text-gray-700 block mb-1">{{ l('Unit / Branch Work Unit *', 'Unit / Kantor Cabang *') }}</label>
              <div class="relative">
                <Building class="w-3.5 h-3.5 text-gray-400 absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none" />
                <input
                  v-model="form.unit"
                  type="text"
                  required
                  :placeholder="l('e.g. Operasional Pelatihan', 'Contoh: Operasional Pelatihan')"
                  class="w-full bg-[#f4f6f5] rounded-xl pl-9 pr-3.5 py-2.5 border border-gray-200 focus:border-[#0067AC] focus:bg-white focus:outline-none"
                />
              </div>
            </div>
            <div>
              <label class="font-bold text-gray-700 block mb-1">{{ l('Grade', 'Grade / Golongan') }}</label>
              <input
                v-model="form.golongan"
                type="text"
                :placeholder="l('e.g. B, D, E, F, G', 'Contoh: B, D, E, F, G')"
                class="w-full bg-[#f4f6f5] rounded-xl px-3.5 py-2.5 border border-gray-200 focus:border-[#0067AC] focus:bg-white focus:outline-none"
              />
            </div>

            <div>
              <label class="font-bold text-gray-700 block mb-1">{{ l('Gender', 'Gender (Jenis Kelamin)') }}</label>
              <AppSearchableSelect
                v-model="form.jk"
                :options="jkOptions"
                :placeholder="l('Select gender...', 'Pilih jenis kelamin...')"
                :search-placeholder="l('Search...', 'Cari...')"
                input-class="bg-[#f4f6f5] rounded-xl px-3.5 py-2.5 border-gray-200"
              />
            </div>
            <div>
              <label class="font-bold text-gray-700 block mb-1">{{ l('Employment Status *', 'Status Kekaryawanan *') }}</label>
              <AppSearchableSelect
                v-model="form.st_kerja"
                :options="employeeStKerjaOptions"
                :placeholder="l('Select status...', 'Pilih status...')"
                :search-placeholder="l('Search status...', 'Cari status...')"
                input-class="bg-[#f4f6f5] rounded-xl px-3.5 py-2.5 border-gray-200"
              />
            </div>

            <div>
              <label class="font-bold text-gray-700 block mb-1">{{ l('Join Date', 'Join Date (Tanggal Masuk)') }}</label>
              <input
                v-model="form.tgl_masuk"
                type="date"
                class="w-full bg-[#f4f6f5] rounded-xl px-3.5 py-2.5 border border-gray-200 focus:border-[#0067AC] focus:bg-white focus:outline-none font-mono"
              />
            </div>
            <div>
              <label class="font-bold text-gray-700 block mb-1">{{ l('Annual Training Hour Target', 'Target Jam Pelatihan Tahunan') }}</label>
              <input
                v-model.number="form.target_jam_pelatihan"
                type="number"
                min="1"
                placeholder="20"
                class="w-full bg-[#f4f6f5] rounded-xl px-3.5 py-2.5 border border-gray-200 focus:border-[#0067AC] focus:bg-white focus:outline-none"
              />
            </div>

            <div>
              <label class="font-bold text-gray-700 block mb-1">{{ l('Preferred Name', 'Nama Panggilan') }}</label>
              <input
                v-model="form.nama_panggilan"
                type="text"
                :placeholder="l('Optional nickname', 'Opsional nama panggilan')"
                class="w-full bg-[#f4f6f5] rounded-xl px-3.5 py-2.5 border border-gray-200 focus:border-[#0067AC] focus:bg-white focus:outline-none"
              />
            </div>
            <div>
              <label class="font-bold text-gray-700 block mb-1">{{ l('Mobile Number', 'No. Ponsel') }}</label>
              <input
                v-model="form.hp"
                type="text"
                placeholder="+62 811-xxx"
                class="w-full bg-[#f4f6f5] rounded-xl px-3.5 py-2.5 border border-gray-200 focus:border-[#0067AC] focus:bg-white focus:outline-none"
              />
            </div>
          </div>
        </div>

        <!-- Section 2: Bank Account -->
        <div class="bg-white rounded-3xl p-6 border border-gray-100 shadow-sm space-y-4">
          <div class="flex items-center gap-2 pb-3 border-b border-gray-100">
            <CreditCard class="w-4 h-4 text-[#0067AC]" />
            <div>
              <h3 class="font-extrabold text-sm text-gray-900">{{ l('Bank Account (Auto-fill Reimbursement)', 'Rekening Bank Karyawan (Auto-fill Klaim / Pembayaran)') }}</h3>
              <p class="text-[11px] text-gray-400">{{ l('Used automatically in Employee Reimbursement & Transaction Disbursements.', 'Dipakai otomatis pada pencairan reimbursement & pengajuan pembayaran.') }}</p>
            </div>
          </div>

          <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
            <div>
              <label class="font-bold text-gray-700 block mb-1">{{ l('Bank Name', 'Nama Bank') }}</label>
              <input
                v-model="form.bank_name"
                type="text"
                placeholder="Bank BWS / Mandiri"
                class="w-full bg-[#f4f6f5] rounded-xl px-3.5 py-2.5 border border-gray-200 focus:border-[#0067AC] focus:bg-white focus:outline-none"
              />
            </div>
            <div>
              <label class="font-bold text-gray-700 block mb-1">{{ l('Account Number', 'No. Rekening') }}</label>
              <input
                v-model="form.account_number"
                type="text"
                placeholder="1001-2002-3003"
                class="w-full bg-[#f4f6f5] rounded-xl px-3.5 py-2.5 border border-gray-200 font-mono focus:border-[#0067AC] focus:bg-white focus:outline-none"
              />
            </div>
            <div>
              <label class="font-bold text-gray-700 block mb-1">{{ l('Account Holder Name', 'Nama Pemilik Rekening') }}</label>
              <input
                v-model="form.account_name"
                type="text"
                placeholder="Sesuai buku tabungan"
                class="w-full bg-[#f4f6f5] rounded-xl px-3.5 py-2.5 border border-gray-200 focus:border-[#0067AC] focus:bg-white focus:outline-none"
              />
            </div>
          </div>
        </div>
      </div>

      <!-- Right Column: Portal Access, RBAC Role, Password & Save -->
      <div class="space-y-5">
        <div class="bg-white rounded-3xl p-6 border border-gray-100 shadow-sm space-y-4">
          <div class="flex items-center gap-2 pb-3 border-b border-gray-100">
            <KeyRound class="w-4 h-4 text-[#0067AC]" />
            <div>
              <h3 class="font-extrabold text-sm text-gray-900">{{ l('User Access & RBAC Rules', 'Akses Aplikasi & Role RBAC') }}</h3>
              <p class="text-[11px] text-gray-400">{{ l('Synced directly to unified User account', 'Otomatis tersimpan ke akun User karyawan') }}</p>
            </div>
          </div>

          <div class="space-y-3">
            <label
              class="flex items-start gap-3 p-3.5 rounded-2xl border cursor-pointer transition"
              :class="form.can_access_employee_portal ? 'bg-emerald-50/70 border-emerald-300 ring-1 ring-emerald-200' : 'bg-[#f8faf9] border-gray-200'"
            >
              <input
                v-model="form.can_access_employee_portal"
                type="checkbox"
                class="mt-0.5 w-4 h-4 rounded border-gray-300 text-emerald-600 focus:ring-emerald-500"
              />
              <div>
                <span class="font-extrabold text-gray-900 flex items-center gap-1.5">
                  <Smartphone class="w-3.5 h-3.5 text-emerald-600" />
                  <span>{{ l('Portal Employee', 'Portal Employee') }}</span>
                </span>
                <span class="text-[11px] text-gray-500 block mt-0.5">
                  {{ l('Default active for employees: Classes, Attendance, Exams, Certificates & Reimbursements.', 'Bawaan aktif untuk karyawan: Kelas, Absen, Ujian, Sertifikat & Reimburse.') }}
                </span>
              </div>
            </label>

            <label
              class="flex items-start gap-3 p-3.5 rounded-2xl border cursor-pointer transition"
              :class="form.can_access_superapp ? 'bg-[#EBF4FC]/70 border-[#0067AC] ring-1 ring-blue-200' : 'bg-[#f8faf9] border-gray-200'"
            >
              <input
                v-model="form.can_access_superapp"
                type="checkbox"
                class="mt-0.5 w-4 h-4 rounded border-gray-300 text-[#0067AC] focus:ring-[#0067AC]"
              />
              <div>
                <span class="font-extrabold text-gray-900 flex items-center gap-1.5">
                  <ShieldCheck class="w-3.5 h-3.5 text-[#0067AC]" />
                  <span>{{ l('Superapps (LIS Admin)', 'Superapps (LIS Admin)') }}</span>
                </span>
                <span class="text-[11px] text-gray-500 block mt-0.5">
                  {{ l('Allow login to LIS Superapps dashboard governed by the RBAC Role below.', 'Izinkan masuk ke Superapps admin sesuai checklist Rules pada Role RBAC di bawah.') }}
                </span>
              </div>
            </label>

            <div>
              <label class="font-bold text-gray-700 block mb-1">{{ l('RBAC Role / Rules', 'Pilih Role / Rules RBAC') }}</label>
              <AppSearchableSelect
                v-model="form.level_id"
                :options="levelSelectOptions"
                :placeholder="l('Select Role & Rules...', 'Pilih Role & Rules...')"
                :search-placeholder="l('Search role...', 'Cari role...')"
                input-class="bg-[#f4f6f5] rounded-xl px-3.5 py-2.5 border-gray-200 font-bold text-gray-800"
              />
              <p v-if="selectedRoleSummary?.keterangan" class="text-[11px] text-gray-500 mt-1.5 leading-relaxed">
                {{ selectedRoleSummary.keterangan }}
              </p>
            </div>

            <div class="pt-2 border-t border-gray-100">
              <label class="font-bold text-gray-700 flex items-center gap-1.5 mb-1">
                <Lock class="w-3.5 h-3.5 text-gray-400" />
                <span>{{ editingKaryawan?.user ? l('Reset Login Password (Optional)', 'Ubah Kata Sandi Login (Opsional)') : l('Initial Login Password (Optional)', 'Kata Sandi Awal Akun (Opsional)') }}</span>
              </label>
              <input
                v-model="form.password"
                type="password"
                minlength="6"
                :placeholder="editingKaryawan?.user ? l('Leave blank to keep existing password', 'Kosongkan jika tidak mengubah kata sandi') : l('Default: password123', 'Kosongkan untuk bawaan: password123')"
                class="w-full bg-[#f4f6f5] rounded-xl px-3.5 py-2.5 border border-gray-200 focus:border-[#0067AC] focus:bg-white focus:outline-none"
              />
            </div>
          </div>

          <div class="pt-4 border-t border-gray-100 flex flex-col gap-2">
            <button
              type="submit"
              :disabled="saving"
              class="w-full bg-[#0067AC] hover:bg-[#00528c] text-white px-5 py-3 rounded-full text-xs font-bold transition flex items-center justify-center gap-2 shadow-sm disabled:opacity-50 cursor-pointer"
            >
              <RefreshCw v-if="saving" class="w-4 h-4 animate-spin" />
              <Save v-else class="w-4 h-4" />
              <span>{{ editingKaryawan ? l('Save Employee & Sync User', 'Simpan Perubahan & Sinkron User') : l('Save Employee & Create User', 'Simpan Karyawan & Hubungkan User') }}</span>
            </button>
            <button
              type="button"
              @click="emit('cancel')"
              class="w-full px-4 py-2.5 rounded-full text-xs font-semibold bg-gray-100 hover:bg-gray-200 text-gray-700 transition cursor-pointer"
            >
              {{ l('Cancel', 'Batal') }}
            </button>
          </div>
        </div>
      </div>
    </form>
  </div>
</template>
