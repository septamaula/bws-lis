<script setup>
import { computed, ref, onMounted } from 'vue'
import { useRouter } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import apiClient from '@/api/client'
import { useI18n } from '@/i18n'

const { l, t } = useI18n()
import {
  Lock,
  Mail,
  Eye,
  EyeOff,
  ArrowRight,
  ShieldCheck,
  UserCheck,
  ChevronDown,
  ChevronUp,
  AlertCircle,
  Building2,
  Award,
  Clock,
  Sparkles,
  UserRound,
  ShieldAlert,
  X
} from 'lucide-vue-next'

const router = useRouter()
const auth = useAuthStore()
const baseUrl = import.meta.env.BASE_URL || '/'

const demoUsers = ref([])
const selectedUser = ref(null)
const email = ref('admin@bws.co.id')
const password = ref('password123')
const remember = ref(true)
const targetApp = ref('superapp') // 'superapp' | 'employee'
const showPassword = ref(false)
const showAllRoles = ref(false)
const processing = ref(false)
const errorMessage = ref('')

// Access Denied Notification Modal
const noAccessModal = ref({
  open: false,
  code: '',
  title: '',
  message: '',
  canSwitchEmployee: false,
  canSwitchSuperapp: false
})

onMounted(async () => {
  try {
    const { data } = await apiClient.get('/demo-users')
    demoUsers.value = data.demoUsers || []
    if (demoUsers.value.length > 0) {
      quickSelectUser(demoUsers.value[0])
    }
  } catch (err) {
    console.error('Failed loading demo users:', err)
  }
})

function quickSelectUser(user) {
  selectedUser.value = user
  email.value = user.email
  password.value = 'password123'
  errorMessage.value = ''
  // Align the destination picker with the selected account's actual access
  // so demo/quick-select never defaults to a portal the user cannot enter.
  const canSuperapp = user.can_access_superapp !== false
  const canEmployee = user.can_access_employee_portal !== false
  if (!canSuperapp && canEmployee) {
    targetApp.value = 'employee'
  } else if (canSuperapp) {
    targetApp.value = 'superapp'
  }
}

function getInitials(name) {
  if (!name) return 'BW'
  const parts = name.split(' ')
  return parts.length > 1 ? (parts[0][0] + parts[1][0]).toUpperCase() : parts[0].slice(0, 2).toUpperCase()
}

async function submit() {
  processing.value = true
  errorMessage.value = ''
  noAccessModal.value.open = false
  try {
    await auth.login(email.value, password.value, remember.value, targetApp.value)
    // Backend (AuthApiController::login) already validated target_app access.
    router.push({ name: targetApp.value === 'employee' ? 'employee' : 'dashboard' })
  } catch (err) {
    const status = err.response?.status
    const resp = err.response?.data || {}
    if (status === 403 && ['NO_SUPERAPP_ACCESS', 'NO_EMPLOYEE_PORTAL_ACCESS', 'NO_APP_ACCESS', 'ACCOUNT_INACTIVE'].includes(resp.code)) {
      // Bilingual copy lives on the client so the message follows the
      // language switcher; the backend message is Indonesian-only.
      const accessCopy = {
        ACCOUNT_INACTIVE: {
          title: t('login.access.accountInactiveTitle'),
          message: t('login.access.accountInactiveMessage')
        },
        NO_SUPERAPP_ACCESS: {
          title: t('login.access.restrictedTitle'),
          message: t('login.access.restrictedMessageSelectedApp')
        },
        NO_EMPLOYEE_PORTAL_ACCESS: {
          title: t('login.access.restrictedTitle'),
          message: t('login.access.restrictedMessageSelectedApp')
        },
        NO_APP_ACCESS: {
          title: t('login.access.restrictedTitle'),
          message: t('login.access.restrictedMessageAnyApp')
        }
      }
      const copy = accessCopy[resp.code]
      noAccessModal.value = {
        open: true,
        code: resp.code,
        title: copy?.title || t('login.access.restrictedTitle'),
        message: copy?.message || t('login.access.defaultMessage'),
        canSwitchEmployee: Boolean(resp.allowed_apps?.employee) && targetApp.value !== 'employee',
        canSwitchSuperapp: Boolean(resp.allowed_apps?.superapp) && targetApp.value !== 'superapp'
      }
      return
    }
    errorMessage.value =
      resp.errors?.email?.[0] ||
      resp.message ||
      l('Invalid email or password. Please try again.', 'Email atau kata sandi tidak sesuai. Silakan coba lagi.')
  } finally {
    processing.value = false
  }
}

async function switchDestinationAndRetry(nextApp) {
  noAccessModal.value.open = false
  targetApp.value = nextApp
  await submit()
}

/**
 * Theme tokens that crossfade smoothly between the Admin (Superapps) and
 * Employee portal identities, so switching destinations feels intentional.
 */
const loginTheme = computed(() => {
  if (targetApp.value === 'employee') {
    return {
      page: 'bg-[#F1FAF6]',
      panel: 'bg-[#064E3B]',
      accentText: 'text-emerald-300',
      accentBadge: 'bg-emerald-400/25 border-emerald-300/40 text-emerald-200',
      submit:
        'bg-gradient-to-r from-[#064E3B] via-[#047857] to-[#10B981] hover:from-[#022C22] hover:to-[#059669] shadow-emerald-900/25'
    }
  }
  return {
    page: 'bg-[#F5F9FD]',
    panel: 'bg-[#002855]',
    accentText: 'text-[#00A0E9]',
    accentBadge: 'bg-[#00A0E9]/25 border-[#00A0E9]/40 text-[#00A0E9]',
    submit:
      'bg-gradient-to-r from-[#002855] via-[#003876] to-[#0067AC] hover:from-[#001D40] hover:to-[#0055A5] shadow-[#003876]/25'
  }
})
</script>

<template>
  <div
    class="min-h-screen text-slate-800 flex items-center justify-center p-6 sm:p-10 lg:p-12 font-sans selection:bg-[#00A0E9] selection:text-white relative transition-colors duration-700 ease-in-out"
    :class="loginTheme.page"
  >
    
    <!-- Top-Right Language Switcher -->
    <div class="fixed top-4 right-5 z-50">
      <LanguageSwitcher />
    </div>

    <!-- Clean Havenix Split Layout (Unboxed Canvas) -->
    <div class="w-full max-w-6xl grid grid-cols-1 lg:grid-cols-12 gap-10 lg:gap-16 items-center">
      
      <!-- ======================================================== -->
      <!-- LEFT COLUMN: LOGIN FORM & 1-CLICK ROLES (~50%)          -->
      <!-- ======================================================== -->
      <div class="lg:col-span-6 flex flex-col justify-center space-y-6">
        
        <!-- Top Logo: Official Bank Woori Saudara + Title BWS - LIS -->
        <div class="flex items-center justify-between">
          <div class="flex items-center gap-3">
            <!-- Official BWS Logo Primary (Resmi) -->
            <img :src="`${baseUrl}images/bws-logo-primary.png`" alt="Bank Woori Saudara" class="h-10 sm:h-11 w-auto object-contain" />
          </div>

          <!-- Title Badge: BWS - LIS -->
          <div class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-[#EBF4FC] border border-[#00A0E9]/30 text-[#0067AC] text-xs font-extrabold tracking-tight">
            <span class="w-2 h-2 rounded-full bg-[#00A0E9] animate-pulse"></span>
            <span>BWS - LIS</span>
          </div>
        </div>

        <!-- Heading & Subtitle (Havenix Style) -->
        <div class="space-y-1 pb-2">
          <h1 class="text-3xl sm:text-4xl font-extrabold tracking-tight transition-colors duration-500" :class="targetApp === 'employee' ? 'text-emerald-900' : 'text-[#002855]'">
            {{ $t('login.welcomeBack') }}
          </h1>
          <p class="text-xs sm:text-sm text-slate-500">
            {{ $t('login.subtitle') }}
          </p>
        </div>

        <!-- Alert Error -->
        <div v-if="errorMessage" class="p-3 rounded-2xl bg-rose-50 border border-rose-200 text-rose-700 text-xs flex items-center gap-2">
          <AlertCircle class="w-4 h-4 shrink-0 text-rose-500" />
          <span>{{ errorMessage }}</span>
        </div>

        <!-- Form Inputs (Havenix Style) -->
        <form @submit.prevent="submit" class="space-y-4">
          <!-- Email / NIK Input -->
          <div>
            <label class="block text-xs font-bold text-slate-700 mb-1.5">{{ $l('Corporate Email / NIK', 'Email Korporat / NIK') }}</label>
            <div class="relative">
              <input
                v-model="email"
                type="text"
                autocomplete="username"
                required
                :placeholder="$l('employee.name@bws.co.id or NIK (e.g. BWS-ADM-001)', 'nama.pegawai@bws.co.id atau NIK (misal: BWS-ADM-001)')"
                class="w-full px-4 py-3.5 rounded-2xl bg-[#F8FAFC] border border-slate-200 text-slate-900 placeholder-slate-400 text-xs sm:text-sm focus:outline-none focus:border-[#0067AC] focus:ring-2 focus:ring-[#00A0E9]/20 focus:bg-white transition"
              />
              <Mail class="w-4 h-4 text-slate-400 absolute right-4 top-4 pointer-events-none" />
            </div>
          </div>

          <!-- Password Input -->
          <div>
            <div class="flex items-center justify-between mb-1.5">
              <label class="block text-xs font-bold text-slate-700">{{ $l('Password', 'Kata Sandi') }}</label>
              <span class="text-[11px] font-mono text-[#0067AC] bg-[#EBF4FC] px-2 py-0.5 rounded-md">{{ $l('Default: password123', 'Standar: password123') }}</span>
            </div>
            <div class="relative">
              <input
                v-model="password"
                :type="showPassword ? 'text' : 'password'"
                required
                class="w-full px-4 py-3.5 rounded-2xl bg-[#F8FAFC] border border-slate-200 text-slate-900 placeholder-slate-400 text-xs sm:text-sm focus:outline-none focus:border-[#0067AC] focus:ring-2 focus:ring-[#00A0E9]/20 focus:bg-white transition"
              />
              <button
                type="button"
                @click="showPassword = !showPassword"
                class="absolute right-4 top-4 text-slate-400 hover:text-slate-600 transition cursor-pointer"
              >
                <Eye v-if="!showPassword" class="w-4 h-4" />
                <EyeOff v-else class="w-4 h-4" />
              </button>
            </div>
          </div>

          <!-- Destination Portal Choice (Superapps vs Portal Employee) -->
          <div class="space-y-1.5">
            <label class="block text-xs font-bold text-slate-700">{{ $t('login.destinationApplication') }}</label>
            <div class="grid grid-cols-2 gap-2.5">
              <button
                type="button"
                @click="targetApp = 'superapp'"
                class="p-3 rounded-2xl border text-left transition-all duration-500 ease-out flex items-start gap-2.5 cursor-pointer"
                :class="targetApp === 'superapp'
                  ? 'bg-[#EBF4FC] border-[#0067AC] ring-2 ring-[#0067AC]/20 text-[#002855] shadow-sm'
                  : 'bg-[#F8FAFC] border-slate-200 text-slate-600 hover:border-slate-300'"
              >
                <div class="w-8 h-8 rounded-xl flex items-center justify-center shrink-0 transition-colors duration-500" :class="targetApp === 'superapp' ? 'bg-[#0067AC] text-white' : 'bg-white text-slate-500 border border-slate-200'">
                  <ShieldCheck class="w-4 h-4" />
                </div>
                <div class="min-w-0">
                  <span class="block text-xs font-extrabold leading-tight">{{ $t('login.superapps') }}</span>
                  <span class="block text-[10px] text-slate-500 mt-0.5 leading-tight">{{ $t('login.superappsSubtitle') }}</span>
                </div>
              </button>

              <button
                type="button"
                @click="targetApp = 'employee'"
                class="p-3 rounded-2xl border text-left transition-all duration-500 ease-out flex items-start gap-2.5 cursor-pointer"
                :class="targetApp === 'employee'
                  ? 'bg-emerald-50 border-emerald-600 ring-2 ring-emerald-500/20 text-emerald-950 shadow-sm'
                  : 'bg-[#F8FAFC] border-slate-200 text-slate-600 hover:border-slate-300'"
              >
                <div class="w-8 h-8 rounded-xl flex items-center justify-center shrink-0 transition-colors duration-500" :class="targetApp === 'employee' ? 'bg-emerald-600 text-white' : 'bg-white text-slate-500 border border-slate-200'">
                  <UserRound class="w-4 h-4" />
                </div>
                <div class="min-w-0">
                  <span class="block text-xs font-extrabold leading-tight">{{ $t('login.employeePortal') }}</span>
                  <span class="block text-[10px] text-slate-500 mt-0.5 leading-tight">{{ $t('login.employeePortalSubtitle') }}</span>
                </div>
              </button>
            </div>
          </div>

          <!-- Remember me & Forgot Password Row (Havenix Style) -->
          <div class="flex items-center justify-between text-xs pt-1">
            <label class="flex items-center gap-2 cursor-pointer text-slate-600 font-medium select-none">
              <input
                v-model="remember"
                type="checkbox"
                class="w-4 h-4 rounded border-slate-300 text-[#0067AC] focus:ring-[#00A0E9]"
              />
              <span>{{ $l('Remember me', 'Ingat saya') }}</span>
            </label>
            <a href="#" class="text-[#0067AC] hover:text-[#002855] font-semibold transition" @click.prevent>
              {{ $l('Forgot Password?', 'Lupa Kata Sandi?') }}
            </a>
          </div>

          <!-- Primary Submit Button (Havenix Style, themed per destination) -->
          <button
            type="submit"
            :disabled="processing"
            class="w-full py-4 rounded-2xl text-white font-bold text-sm shadow-lg transition-all duration-500 transform active:scale-[0.98] flex items-center justify-center gap-2 cursor-pointer disabled:opacity-50"
            :class="loginTheme.submit"
          >
            <span v-if="!processing">{{ $l('Sign In', 'Masuk') }}</span>
            <span v-else>{{ $l('Authenticating...', 'Memverifikasi Kredensial...') }}</span>
            <ArrowRight v-if="!processing" class="w-4 h-4" />
          </button>
        </form>

        <!-- Footer Sign Up / Helpdesk Link -->
        <div class="text-center text-xs text-slate-500 pt-1">
          <span>{{ $l('Not registered in the system yet? ', 'Belum terdaftar di sistem? ') }}</span>
          <a href="#" class="text-[#0067AC] font-bold hover:underline" @click.prevent>{{ $l('Contact HC Support', 'Hubungi Tim HC BWS') }}</a>
        </div>

      </div>

      <!-- ======================================================== -->
      <!-- RIGHT COLUMN: HAVENIX ARCHED GRAPHIC & STATEMENT (~50%)  -->
      <!-- ======================================================== -->
      <div class="lg:col-span-6 flex items-center justify-center h-full">
        <div
          class="w-full h-full min-h-[500px] lg:min-h-[620px] rounded-tl-[80px] rounded-br-[80px] rounded-tr-[36px] rounded-bl-[36px] overflow-hidden relative shadow-2xl flex flex-col justify-between p-8 sm:p-10 text-white transition-colors duration-700 ease-in-out"
          :class="loginTheme.panel"
        >
          
          <!-- Background Corporate High-Rise Architecture Photo -->
          <img
            src="https://images.unsplash.com/photo-1486406146926-c627a92ad1ab?q=80&w=1200&auto=format&fit=crop"
            alt="Bank Woori Saudara Headquarters"
            class="absolute inset-0 w-full h-full object-cover mix-blend-overlay opacity-60 scale-105"
          />

          <!-- Gradient Overlay following the active destination theme -->
          <div
            class="absolute inset-0 transition-opacity duration-700 ease-in-out"
            :class="targetApp === 'employee'
              ? 'bg-gradient-to-b from-[#064E3B]/90 via-[#047857]/60 to-[#022C22]/95'
              : 'bg-gradient-to-b from-[#002855]/85 via-[#003876]/60 to-[#002855]/95'"
          ></div>

          <!-- Top Open Door Arch Graphic / Accent -->
          <div class="relative z-10 flex items-center justify-between">
            <div class="flex items-center gap-2 bg-white/15 backdrop-blur-md px-3.5 py-1.5 rounded-full border border-white/20 text-xs font-semibold text-white">
              <Sparkles class="w-3.5 h-3.5 transition-colors duration-500" :class="loginTheme.accentText" />
              <span>LIS Platform v2.0</span>
            </div>
            <div class="w-8 h-8 rounded-full bg-white/10 backdrop-blur flex items-center justify-center border border-white/20">
              <Building2 class="w-4 h-4 text-white" />
            </div>
          </div>

          <!-- Center Havenix Statement Text -->
          <div class="relative z-10 space-y-4 max-w-md my-auto pt-10">
            <div class="inline-block px-3 py-1 rounded-xl border text-[11px] font-extrabold uppercase tracking-widest transition-colors duration-500" :class="loginTheme.accentBadge">
              {{ $l('Human Capital Excellence', 'Keunggulan Sumber Daya Manusia') }}
            </div>
            <h2 class="text-2xl sm:text-3xl font-extrabold text-white leading-tight">
              {{ targetApp === 'employee'
                ? $l('Empowering Every BWS Employee Through Lifelong Learning.', 'Memberdayakan Setiap Karyawan BWS Melalui Pembelajaran Berkelanjutan.')
                : $l('Accelerating Banking Competency & Integrity Across BWS.', 'Akselerasi Kompetensi & Integritas Perbankan Insan BWS.') }}
            </h2>
            <p class="text-xs sm:text-sm text-slate-200/90 leading-relaxed">
              {{ targetApp === 'employee'
                ? $l('Your personal self-service portal for training schedules, attendance, certificates, and expense claims.', 'Portal mandiri Anda untuk jadwal pelatihan, kehadiran, sertifikat, dan klaim biaya pelatihan.')
                : $l('An integrated corporate learning platform powered by Dual-Control (Four-Eyes Principle) authorization, end-to-end learning tracking, and Bank Indonesia compliant audit trails.', 'Platform pelatihan terintegrasi dengan validasi kendali ganda (prinsip empat mata), pemantauan progres pembelajaran menyeluruh, serta rekam jejak audit sesuai ketentuan Bank Indonesia.') }}
            </p>
          </div>

          <!-- Bottom Floating Glass Badge -->
          <div class="relative z-10 bg-white/10 backdrop-blur-md border border-white/20 rounded-2xl p-4 sm:p-5 flex items-center justify-between gap-4 shadow-xl">
            <div class="flex items-center gap-3">
              <div class="w-10 h-10 rounded-xl bg-white/15 flex items-center justify-center shrink-0">
                <ShieldCheck class="w-5 h-5 text-white" />
              </div>
              <div>
                <p class="text-xs font-extrabold text-white">Bank Woori Saudara</p>
                <p class="text-[11px] text-slate-300">{{ $l('Bank Indonesia Regulatory Compliance', 'Standar Kepatuhan Bank Indonesia') }}</p>
              </div>
            </div>
            <div class="border-l border-white/20 pl-4 text-right">
              <span class="text-xs font-mono font-extrabold block transition-colors duration-500" :class="loginTheme.accentText">100%</span>
              <span class="text-[10px] text-slate-300">{{ $l('Audit Ready', 'Siap Audit') }}</span>
            </div>
          </div>

        </div>
      </div>

    </div>

    <!-- NO-ACCESS NOTIFICATION MODAL -->
    <div v-if="noAccessModal.open" class="fixed inset-0 z-50 flex items-center justify-center p-4">
      <div class="fixed inset-0 bg-slate-950/65 backdrop-blur-xs" @click="noAccessModal.open = false"></div>
      <div class="relative z-10 bg-white rounded-3xl max-w-md w-full p-6 shadow-2xl border border-gray-100 space-y-4">
        <div class="flex items-start justify-between gap-3">
          <div class="flex items-center gap-3 min-w-0">
            <div class="w-11 h-11 rounded-2xl bg-rose-50 border border-rose-200 text-rose-600 flex items-center justify-center shrink-0">
              <ShieldAlert class="w-5 h-5" />
            </div>
            <div class="min-w-0">
              <h3 class="text-base font-extrabold text-gray-900 leading-tight">{{ noAccessModal.title }}</h3>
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
          <button
            type="button"
            @click="noAccessModal.open = false"
            class="px-4 py-2 rounded-full bg-gray-100 hover:bg-gray-200 text-gray-700 text-xs font-bold cursor-pointer"
          >
            {{ $t('common.close') }}
          </button>
          <button
            v-if="noAccessModal.canSwitchEmployee"
            type="button"
            @click="switchDestinationAndRetry('employee')"
            class="px-5 py-2 rounded-full bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-extrabold flex items-center gap-1.5 cursor-pointer"
          >
            <ArrowRight class="w-3.5 h-3.5" />
            <span>{{ $t('login.access.continueToEmployee') }}</span>
          </button>
          <button
            v-if="noAccessModal.canSwitchSuperapp"
            type="button"
            @click="switchDestinationAndRetry('superapp')"
            class="px-5 py-2 rounded-full bg-[#0067AC] hover:bg-[#00528c] text-white text-xs font-extrabold flex items-center gap-1.5 cursor-pointer"
          >
            <ShieldCheck class="w-3.5 h-3.5" />
            <span>{{ $t('login.access.continueToSuperapp') }}</span>
          </button>
        </div>
      </div>
    </div>

  </div>
</template>
