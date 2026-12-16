<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import {
  Mail,
  Eye,
  EyeOff,
  ArrowRight,
  ShieldCheck,
  AlertCircle,
  Sparkles,
  Building2,
  Smartphone,
  CheckCircle2,
  ShieldAlert,
  X,
} from 'lucide-vue-next';
import apiClient from '@/api/client';
import type { LearnerUser } from '@/types/learner';
import { useI18n } from '@/i18n';
import LanguageSwitcher from '@/components/LanguageSwitcher.vue';

const emit = defineEmits<{
  (e: 'login-success', user: LearnerUser, token: string): void;
}>();

const { l } = useI18n();
const baseUrl = import.meta.env.BASE_URL || '/';
const demoUsers = ref<LearnerUser[]>([]);
const email = ref<string>('peserta@bws.co.id');
const password = ref<string>('password123');
const targetApp = ref<'employee' | 'superapp'>('employee');
const showPassword = ref<boolean>(false);
const loading = ref<boolean>(false);
const error = ref<string>('');
const noAccessModal = ref<{
  open: boolean;
  code: string;
  title: string;
  message: string;
  canSwitchEmployee: boolean;
  canSwitchSuperapp: boolean;
}>({
  open: false,
  code: '',
  title: '',
  message: '',
  canSwitchEmployee: false,
  canSwitchSuperapp: false,
});

function resolveSuperappUrl(token: string): string {
  const configured = import.meta.env.VITE_OPS_URL;
  if (configured) {
    return `${String(configured).replace(/\/+$/, '')}/login#sso_token=${encodeURIComponent(token)}`;
  }
  const { protocol, hostname, port, pathname, origin } = window.location;
  if (port === '5175') {
    return `${protocol}//${hostname}:5174/login#sso_token=${encodeURIComponent(token)}`;
  }
  if (port === '5174') {
    return `${protocol}//${hostname}:5173/login#sso_token=${encodeURIComponent(token)}`;
  }
  if (pathname.includes('/mobile')) {
    return `${origin}${pathname.replace(/\/mobile.*$/, '/admin/login')}#sso_token=${encodeURIComponent(token)}`;
  }
  return `${origin}/admin/login#sso_token=${encodeURIComponent(token)}`;
}

const quickDemoUsers = computed(() =>
  demoUsers.value.filter((u) =>
    ['Employee / Participant', 'Facilitator / Trainer', 'Super Admin'].includes(u.role_name)
  )
);

onMounted(() => {
  apiClient
    .get('/demo-users')
    .then((res) => {
      const users: LearnerUser[] = res.data.demoUsers || [];
      demoUsers.value = users;
      const learner = users.find((u) => u.role_name === 'Employee / Participant') || users[0];
      if (learner) {
        email.value = learner.email;
      }
    })
    .catch(() => {
      // Offline or unreachable fallback
    });
});

async function handleSubmit() {
  loading.value = true;
  error.value = '';
  noAccessModal.value.open = false;
  try {
    const { data } = await apiClient.post('/auth/login', {
      email: email.value,
      password: password.value,
      target_app: targetApp.value,
    });
    if (targetApp.value === 'superapp') {
      window.location.href = resolveSuperappUrl(data.token);
      return;
    }
    sessionStorage.setItem('bws_pwa_token', data.token);
    sessionStorage.setItem('bws_pwa_user', JSON.stringify(data.user));
    emit('login-success', data.user, data.token);
  } catch (err: unknown) {
    const axiosErr = err as {
      response?: {
        status?: number;
        data?: {
          code?: string;
          allowed_apps?: { employee?: boolean; superapp?: boolean };
          errors?: { email?: string[] };
          message?: string;
        };
      };
    };
    const status = axiosErr.response?.status;
    const resp = axiosErr.response?.data;
    if (
      status === 403 &&
      resp?.code &&
      ['NO_SUPERAPP_ACCESS', 'NO_EMPLOYEE_PORTAL_ACCESS', 'NO_APP_ACCESS', 'ACCOUNT_INACTIVE'].includes(resp.code)
    ) {
      noAccessModal.value = {
        open: true,
        code: resp.code,
        title:
          resp.code === 'ACCOUNT_INACTIVE'
            ? l('Account Inactive', 'Akun Tidak Aktif')
            : l('Portal Access Restricted', 'Akses Portal Dibatasi'),
        message:
          resp.message ||
          l('You do not have permission to enter the selected portal.', 'Anda tidak memiliki akses masuk ke portal tersebut.'),
        canSwitchEmployee: Boolean(resp.allowed_apps?.employee) && targetApp.value !== 'employee',
        canSwitchSuperapp: Boolean(resp.allowed_apps?.superapp) && targetApp.value !== 'superapp',
      };
      return;
    }
    error.value =
      resp?.errors?.email?.[0] ||
      resp?.message ||
      l(
        'Failed to connect to Bank Woori Saudara authentication server.',
        'Gagal terhubung ke server autentikasi Bank Woori Saudara.'
      );
  } finally {
    loading.value = false;
  }
}

function switchDestinationAndRetry(nextApp: 'employee' | 'superapp') {
  noAccessModal.value.open = false;
  targetApp.value = nextApp;
  void handleSubmit();
}

function getDemoLabel(roleName: string) {
  if (roleName === 'Employee / Participant') {
    return l('Participant (Ahmad Pratama)', 'Peserta (Ahmad Pratama)');
  }
  if (roleName === 'Facilitator / Trainer') {
    return l('Training Facilitator', 'Fasilitator Diklat');
  }
  return l('Super Admin', 'Administrator Utama');
}
</script>

<template>
  <div class="min-h-screen bg-white flex flex-col justify-between selection:bg-[#0067AC] selection:text-white">
    <!-- Top Header -->
    <header class="w-full max-w-7xl mx-auto px-6 py-5 flex items-center justify-between border-b border-gray-100/80">
      <div class="flex items-center gap-3.5">
        <img :src="`${baseUrl}images/bws-logo-primary.png`" alt="Bank Woori Saudara" class="h-8 w-auto object-contain" />
        <div class="h-6 w-px bg-slate-200"></div>
        <div>
          <div class="flex items-center gap-1.5">
            <span class="font-extrabold text-sm text-[#002855] tracking-tight">LIS MOBILE</span>
            <span class="text-[10px] font-bold px-1.5 py-0.5 rounded bg-[#EBF4FC] text-[#0067AC] uppercase">{{ l('Employee', 'Pegawai') }}</span>
          </div>
          <span class="text-[10px] text-gray-400 block -mt-0.5">Learning Integrated System</span>
        </div>
      </div>

      <div class="flex items-center gap-3">
        <div class="hidden sm:flex items-center gap-2 text-xs font-semibold text-gray-500 bg-[#EBF4FC]/60 px-3 py-1.5 rounded-full border border-[#0067AC]/20">
          <Smartphone class="w-3.5 h-3.5 text-[#0067AC]" />
          <span class="text-[#002855]">{{ l('BWS Employee Self-Service Portal', 'Portal Mandiri Pegawai BWS') }}</span>
        </div>
        <LanguageSwitcher />
      </div>
    </header>

    <!-- Main Split Body -->
    <main class="max-w-7xl mx-auto w-full px-6 py-6 lg:py-10 grid grid-cols-1 lg:grid-cols-12 gap-8 lg:gap-12 items-center my-auto">
      <!-- Left Form Column -->
      <div class="lg:col-span-6 max-w-md w-full mx-auto space-y-6">
        <div class="space-y-2">
          <div class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-[#EBF4FC] text-[#0067AC] text-xs font-bold">
            <Sparkles class="w-3.5 h-3.5" />
            <span>{{ l('BWS Employee Learning Portal', 'Portal Belajar Pegawai BWS') }}</span>
          </div>
          <h1 class="text-2xl sm:text-3xl font-extrabold text-[#002855] tracking-tight">
            {{ l('Welcome Back', 'Selamat Datang Kembali') }}
          </h1>
          <p class="text-xs sm:text-sm text-gray-500 leading-relaxed">
            {{ l(
              'Enter your Bank Woori Saudara employee ID (NIK) or corporate email to access your training classes and certificates.',
              'Silakan masukkan NIK atau email korporat Bank Woori Saudara Anda untuk mengakses kelas dan sertifikat.'
            ) }}
          </p>
        </div>

        <div v-if="quickDemoUsers.length > 0" class="space-y-2">
          <label class="block text-[11px] font-bold text-gray-400 uppercase tracking-wider">
            {{ l('Quick Demo Account Sign-In:', 'Pilih Cepat Akun Demo:') }}
          </label>
          <div class="flex flex-wrap gap-2">
            <button
              v-for="u in quickDemoUsers"
              :key="u.id"
              type="button"
              @click="email = u.email; password = 'password123'"
              class="px-3 py-1.5 rounded-xl text-xs font-semibold transition border cursor-pointer"
              :class="email === u.email
                ? 'bg-[#002855] text-white border-[#002855] shadow-sm'
                : 'bg-[#F8FAFC] text-gray-700 border-gray-200 hover:border-[#0067AC] hover:text-[#0067AC]'"
            >
              {{ getDemoLabel(u.role_name) }}
            </button>
          </div>
        </div>

        <div v-if="error" class="p-3.5 rounded-2xl bg-rose-50 border border-rose-200 text-rose-700 text-xs flex items-center gap-2.5">
          <AlertCircle class="w-4 h-4 shrink-0" />
          <span class="font-medium">{{ error }}</span>
        </div>

        <form @submit.prevent="handleSubmit" class="space-y-4">
          <div class="space-y-1.5">
            <label class="block text-xs font-bold text-gray-700">
              {{ l('Corporate Email or NIK', 'Email Korporat atau NIK') }}
            </label>
            <div class="relative">
              <input
                v-model="email"
                type="text"
                required
                class="w-full bg-[#F8FAFC] rounded-2xl pl-4 pr-10 py-3 text-sm text-gray-900 border border-gray-200 focus:border-[#0067AC] focus:bg-white focus:ring-2 focus:ring-[#0067AC]/15 focus:outline-none transition font-medium"
                :placeholder="l('name@bws.co.id or employee NIK', 'nama@bws.co.id atau NIK pegawai')"
              />
              <Mail class="w-4 h-4 text-gray-400 absolute right-3.5 top-3.5" />
            </div>
          </div>

          <div class="space-y-1.5">
            <div class="flex items-center justify-between">
              <label class="block text-xs font-bold text-gray-700">{{ l('Password', 'Kata Sandi') }}</label>
              <span class="text-[11px] font-mono text-[#0067AC] font-semibold">{{ l('Default: password123', 'Bawaan: password123') }}</span>
            </div>
            <div class="relative">
              <input
                v-model="password"
                :type="showPassword ? 'text' : 'password'"
                required
                class="w-full bg-[#F8FAFC] rounded-2xl pl-4 pr-10 py-3 text-sm text-gray-900 border border-gray-200 focus:border-[#0067AC] focus:bg-white focus:ring-2 focus:ring-[#0067AC]/15 focus:outline-none transition font-medium"
                placeholder="••••••••"
              />
              <button
                type="button"
                @click="showPassword = !showPassword"
                class="absolute right-3.5 top-3.5 text-gray-400 hover:text-gray-600 cursor-pointer"
              >
                <EyeOff v-if="showPassword" class="w-4 h-4" />
                <Eye v-else class="w-4 h-4" />
              </button>
            </div>
          </div>

          <div class="space-y-1.5">
            <label class="block text-xs font-bold text-gray-700">
              {{ l('Destination Portal', 'Pilih Tujuan Aplikasi') }}
            </label>
            <div class="grid grid-cols-2 gap-2.5">
              <button
                type="button"
                @click="targetApp = 'employee'"
                class="p-3 rounded-2xl border text-left transition flex items-start gap-2 cursor-pointer"
                :class="targetApp === 'employee'
                  ? 'bg-emerald-50 border-emerald-600 ring-2 ring-emerald-500/20 text-emerald-950'
                  : 'bg-[#F8FAFC] border-gray-200 text-gray-600 hover:border-gray-300'"
              >
                <Smartphone class="w-4 h-4 shrink-0 mt-0.5" :class="targetApp === 'employee' ? 'text-emerald-600' : 'text-gray-400'" />
                <div>
                  <span class="block text-xs font-extrabold leading-tight">Portal Employee</span>
                  <span class="block text-[10px] text-gray-500 mt-0.5 leading-tight">{{ l('Self-Service', 'Mandiri Pegawai') }}</span>
                </div>
              </button>

              <button
                type="button"
                @click="targetApp = 'superapp'"
                class="p-3 rounded-2xl border text-left transition flex items-start gap-2 cursor-pointer"
                :class="targetApp === 'superapp'
                  ? 'bg-[#EBF4FC] border-[#0067AC] ring-2 ring-[#0067AC]/20 text-[#002855]'
                  : 'bg-[#F8FAFC] border-gray-200 text-gray-600 hover:border-gray-300'"
              >
                <ShieldCheck class="w-4 h-4 shrink-0 mt-0.5" :class="targetApp === 'superapp' ? 'text-[#0067AC]' : 'text-gray-400'" />
                <div>
                  <span class="block text-xs font-extrabold leading-tight">Superapps</span>
                  <span class="block text-[10px] text-gray-500 mt-0.5 leading-tight">{{ l('LIS Admin Ops', 'Portal Admin') }}</span>
                </div>
              </button>
            </div>
          </div>

          <button
            type="submit"
            :disabled="loading"
            class="w-full py-3.5 px-6 rounded-2xl bg-gradient-to-r from-[#002855] via-[#003876] to-[#0067AC] hover:opacity-95 text-white font-bold text-sm shadow-lg shadow-[#003876]/25 transition transform active:scale-[0.98] flex items-center justify-center gap-2.5 disabled:opacity-50 cursor-pointer"
          >
            <span>{{ loading ? l('Authenticating...', 'Mengautentikasi...') : (targetApp === 'superapp' ? l('Sign In to Superapps', 'Masuk ke Superapps') : l('Sign In to Employee Portal', 'Masuk ke Portal Pegawai')) }}</span>
            <ArrowRight v-if="!loading" class="w-4 h-4" />
          </button>
        </form>

        <div class="pt-2 flex items-center justify-center gap-2 text-xs text-gray-400">
          <ShieldCheck class="w-4 h-4 text-[#0067AC]" />
          <span>{{ l('Bank Woori Saudara Integrated Authentication System', 'Sistem Autentikasi Terintegrasi Bank Woori Saudara') }}</span>
        </div>
      </div>

      <!-- Right Havenix Hero Card (Desktop) -->
      <div class="hidden lg:block lg:col-span-6">
        <div class="relative rounded-[32px] overflow-hidden bg-gradient-to-br from-[#002855] via-[#003876] to-[#001D3D] p-8 sm:p-10 text-white shadow-2xl min-h-[500px] flex flex-col justify-between">
          <!-- Background Texture & Glow -->
          <div class="absolute inset-0 bg-[radial-gradient(circle_at_top_right,rgba(0,160,233,0.25),transparent_60%)]"></div>
          <div class="absolute bottom-0 right-0 w-80 h-80 bg-[#0067AC]/20 rounded-full blur-3xl pointer-events-none"></div>

          <!-- Top Badge -->
          <div class="relative z-10 flex items-center justify-between">
            <div class="flex items-center gap-2 bg-white/10 backdrop-blur-md px-3.5 py-1.5 rounded-full border border-white/20 text-xs font-semibold text-white">
              <Sparkles class="w-3.5 h-3.5 text-[#00A0E9]" />
              <span>LIS Platform v2.0</span>
            </div>
            <div class="w-9 h-9 rounded-full bg-white/10 backdrop-blur flex items-center justify-center border border-white/20">
              <Building2 class="w-4 h-4 text-white" />
            </div>
          </div>

          <!-- Statement Content -->
          <div class="relative z-10 space-y-4 max-w-md my-auto pt-8">
            <div class="inline-block px-3 py-1 rounded-xl bg-[#00A0E9]/25 border border-[#00A0E9]/40 text-[#00A0E9] text-[11px] font-extrabold uppercase tracking-widest">
              {{ l('Employee & Staff Self-Service', 'Layanan Mandiri Karyawan & Pegawai') }}
            </div>
            <h2 class="text-2xl sm:text-3xl font-extrabold text-white leading-tight">
              {{ l('Complete Your 20 Annual Training Hours.', 'Tuntaskan 20 Jam Pelatihan Tahunan Anda.') }}
            </h2>
            <p class="text-xs sm:text-sm text-slate-200/90 leading-relaxed">
              {{ l(
                'Access integrated training materials, submit Action Learning Projects, take pre-tests and post-tests, and download official certificates directly from your smartphone or browser.',
                'Akses materi modul pelatihan terintegrasi, kerjakan Proyek Aksi Pembelajaran, ikuti ujian awal dan ujian akhir, serta unduh sertifikat resmi langsung dari ponsel atau peramban Anda.'
              ) }}
            </p>
          </div>

          <!-- Bottom Floating Glass Card -->
          <div class="relative z-10 bg-white/10 backdrop-blur-md border border-white/20 rounded-2xl p-4 flex items-center justify-between gap-4 shadow-xl">
            <div class="flex items-center gap-3">
              <div class="w-10 h-10 rounded-xl bg-[#00A0E9]/30 flex items-center justify-center text-white shrink-0">
                <CheckCircle2 class="w-5 h-5 text-sky-200" />
              </div>
              <div>
                <h4 class="text-xs font-bold text-white">{{ l('PWA & Offline Ready', 'Aplikasi Web & Siap Luring') }}</h4>
                <p class="text-[11px] text-slate-300">{{ l('Installable directly on your phone home screen', 'Dapat dipasang di layar utama ponsel Anda') }}</p>
              </div>
            </div>
            <span class="text-[10px] font-extrabold uppercase tracking-wider bg-white/20 text-white px-2.5 py-1 rounded-full shrink-0">
              {{ l('BI & Banking Compliant', 'Kepatuhan Regulasi BI') }}
            </span>
          </div>
        </div>
      </div>
    </main>

    <!-- Footer -->
    <footer class="w-full border-t border-gray-100 py-4">
      <div class="max-w-7xl mx-auto px-6 flex flex-col sm:flex-row items-center justify-between gap-2 text-xs text-gray-400">
        <span>&copy; 2026 PT Bank Woori Saudara Indonesia 1906 Tbk. All Rights Reserved.</span>
        <span>Learning Integrated System (LIS) Mobile Portal</span>
      </div>
    </footer>

    <!-- NO-ACCESS NOTIFICATION MODAL -->
    <div v-if="noAccessModal.open" class="fixed inset-0 z-50 flex items-center justify-center p-4">
      <div class="fixed inset-0 bg-slate-950/65 backdrop-blur-xs" @click="noAccessModal.open = false"></div>
      <div class="relative z-10 bg-white rounded-3xl max-w-md w-full p-6 shadow-2xl border border-gray-100 space-y-4">
        <div class="flex items-start justify-between gap-3">
          <div class="flex items-start gap-3">
            <div class="w-11 h-11 rounded-2xl bg-rose-50 border border-rose-200 text-rose-600 flex items-center justify-center shrink-0">
              <ShieldAlert class="w-5 h-5" />
            </div>
            <div>
              <h3 class="text-base font-extrabold text-gray-900">{{ noAccessModal.title }}</h3>
              <p class="text-[11px] font-mono text-rose-600 font-bold mt-0.5">{{ noAccessModal.code }}</p>
            </div>
          </div>
          <button type="button" @click="noAccessModal.open = false" class="p-1.5 rounded-full hover:bg-gray-100 text-gray-400 cursor-pointer">
            <X class="w-4 h-4" />
          </button>
        </div>
        <div class="p-3.5 rounded-2xl bg-rose-50/70 border border-rose-200 text-xs text-rose-900 leading-relaxed">
          {{ noAccessModal.message }}
        </div>
        <div class="flex flex-wrap items-center justify-end gap-2 pt-2 border-t border-gray-100">
          <button type="button" @click="noAccessModal.open = false" class="px-4 py-2 rounded-full bg-gray-100 hover:bg-gray-200 text-gray-700 text-xs font-bold cursor-pointer">
            {{ l('Close', 'Tutup') }}
          </button>
          <button
            v-if="noAccessModal.canSwitchEmployee"
            type="button"
            @click="switchDestinationAndRetry('employee')"
            class="px-5 py-2 rounded-full bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-extrabold cursor-pointer"
          >
            {{ l('Enter Portal Employee', 'Masuk ke Portal Employee') }}
          </button>
          <button
            v-if="noAccessModal.canSwitchSuperapp"
            type="button"
            @click="switchDestinationAndRetry('superapp')"
            class="px-5 py-2 rounded-full bg-[#0067AC] hover:bg-[#00528c] text-white text-xs font-extrabold cursor-pointer"
          >
            {{ l('Enter Superapps', 'Masuk ke Superapps') }}
          </button>
        </div>
      </div>
    </div>
  </div>
</template>
