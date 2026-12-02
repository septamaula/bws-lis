<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue';
import {
  Calendar,
  Award,
  FileText,
  Clock,
  CheckCircle,
  MapPin,
  QrCode,
  Printer,
  LogOut,
  WifiOff,
  User,
  ShieldCheck,
  BookOpen,
  UploadCloud,
  RefreshCw,
  Star,
  CalendarOff,
  FileCheck2,
  Download,
  TrendingUp,
  X,
} from 'lucide-vue-next';
import {
  useLearnerPortal,
  useSubmitTask,
  useSubmitLeaveConfirmation,
  useSubmitCourseEvaluation,
  useSignCommitment,
} from '@/composables/useLearnerData';
import type { EnrolledClass, LearnerTask, LearnerUser } from '@/types/learner';
import apiClient from '@/api/client';
import { useI18n } from '@/i18n';
import LanguageSwitcher from '@/components/LanguageSwitcher.vue';

const props = defineProps<{
  user: LearnerUser;
}>();

const emit = defineEmits<{
  (e: 'logout'): void;
}>();

const { l, locale } = useI18n();
const activeTab = ref<'classes' | 'tasks' | 'certificates'>('classes');
const isOnline = ref<boolean>(navigator.onLine);
const selectedCert = ref<EnrolledClass | null>(null);
const toastMsg = ref<string>('');
const toastError = ref<string>('');

// Task upload modal state
const taskModal = ref<LearnerTask | null>(null);
const taskNotes = ref<string>('');
const taskFile = ref<File | null>(null);

// Leave confirmation modal state
const leaveClass = ref<EnrolledClass | null>(null);
const leaveStatus = ref<string>('Absent - Sick');
const leaveNotes = ref<string>('');
const leaveAttachment = ref<File | null>(null);

// List Evl Evaluation modal state (1-4 scale)
const evalClass = ref<EnrolledClass | null>(null);
const materialScores = ref<number[]>([4, 4, 4]);
const instructorScores = ref<Array<{ slot: string; name: string; scores: number[] }>>([]);
const committeeScores = ref<number[]>([4, 4, 4]);
const evalFeedback = ref<string>('');

// E-Commitment modal state
const commitmentClass = ref<EnrolledClass | null>(null);
const commitmentAgreed = ref<boolean>(false);

// Materials drawer modal state
const materialsClass = ref<EnrolledClass | null>(null);

const { data, isLoading, refetch, isFetching } = useLearnerPortal(true);
const submitTaskMutation = useSubmitTask();
const submitLeaveMutation = useSubmitLeaveConfirmation();
const submitEvaluationMutation = useSubmitCourseEvaluation();
const signCommitmentMutation = useSignCommitment();

function handleOnline() {
  isOnline.value = true;
}

function handleOffline() {
  isOnline.value = false;
}

onMounted(() => {
  window.addEventListener('online', handleOnline);
  window.addEventListener('offline', handleOffline);
});

onUnmounted(() => {
  window.removeEventListener('online', handleOnline);
  window.removeEventListener('offline', handleOffline);
});

const currentUser = computed(() => data.value?.user || props.user);
const kpis = computed(() => data.value?.kpis);
const enrolledClasses = computed(() => data.value?.enrolledClasses || []);
const tasks = computed(() => data.value?.tasks || []);
const evalCatalog = computed(() => data.value?.evaluation_catalog);
const isPreviewMode = computed(() => Boolean(data.value?.is_preview_mode));

const completedHours = computed(() => kpis.value?.completed_hours ?? 0);
const targetHours = computed(() => kpis.value?.target_hours ?? 20);
const progressPercentage = computed(() =>
  Math.min(100, targetHours.value > 0 ? Math.round((completedHours.value / targetHours.value) * 100) : 0)
);

const certifiedClasses = computed(() =>
  enrolledClasses.value.filter((c) => c.completion_status === 'PASSED' && c.certificate_number)
);

const opsPortalUrl = import.meta.env.VITE_OPS_URL || 'http://localhost:5174';

function notifySuccess(msg: string) {
  toastError.value = '';
  toastMsg.value = msg;
  setTimeout(() => {
    toastMsg.value = '';
  }, 4500);
}

function notifyError(msg: string) {
  toastMsg.value = '';
  toastError.value = msg;
  setTimeout(() => {
    toastError.value = '';
  }, 5000);
}

async function handleLogoutClick() {
  try {
    await apiClient.post('/auth/logout');
  } catch {
    // ignore offline logout
  }
  sessionStorage.removeItem('bws_pwa_token');
  sessionStorage.removeItem('bws_pwa_user');
  emit('logout');
}

function openTaskUploadModal(task: LearnerTask) {
  taskModal.value = task;
  taskNotes.value = '';
  taskFile.value = null;
}

function onTaskFileChange(e: Event) {
  const input = e.target as HTMLInputElement;
  taskFile.value = input.files?.[0] || null;
}

async function handleSubmitTaskForm() {
  if (!taskModal.value) return;
  if (!taskFile.value && !taskNotes.value.trim()) {
    notifyError(
      l(
        'Please attach an Action Plan document or enter implementation notes.',
        'Harap unggah berkas Rencana Aksi atau isi catatan implementasi.'
      )
    );
    return;
  }
  try {
    await submitTaskMutation.mutateAsync({
      enrollmentId: taskModal.value.id,
      notes: taskNotes.value.trim() || undefined,
      file: taskFile.value,
    });
    taskModal.value = null;
    notifySuccess(
      l('Action Plan task submitted successfully!', 'Tugas Rencana Aksi berhasil dikumpulkan!')
    );
  } catch {
    notifyError(
      l('Failed to upload task. Please check your network connection.', 'Gagal mengunggah tugas. Periksa koneksi jaringan.')
    );
  }
}

function openLeaveModal(cls: EnrolledClass) {
  leaveClass.value = cls;
  leaveStatus.value = cls.leave_status || 'Absent - Sick';
  leaveNotes.value = cls.leave_notes || '';
  leaveAttachment.value = null;
}

function onLeaveAttachmentChange(e: Event) {
  const input = e.target as HTMLInputElement;
  leaveAttachment.value = input.files?.[0] || null;
}

async function handleSubmitLeaveForm() {
  if (!leaveClass.value) return;
  try {
    await submitLeaveMutation.mutateAsync({
      enrollmentId: leaveClass.value.id,
      leave_status: leaveStatus.value,
      leave_notes: leaveNotes.value.trim() || undefined,
      attachment: leaveAttachment.value,
    });
    leaveClass.value = null;
    notifySuccess(
      l('Absence confirmation has been recorded.', 'Konfirmasi ketidakhadiran berhasil dikirim.')
    );
  } catch {
    notifyError(
      l('Failed to submit absence confirmation.', 'Gagal mengirim konfirmasi ketidakhadiran.')
    );
  }
}

function openEvalModal(cls: EnrolledClass) {
  evalClass.value = cls;
  const existing = cls.evaluation;
  materialScores.value =
    existing?.material_scores && existing.material_scores.length === 3
      ? [...existing.material_scores]
      : [4, 4, 4];
  committeeScores.value =
    existing?.committee_scores && existing.committee_scores.length === 3
      ? [...existing.committee_scores]
      : [4, 4, 4];

  const instructors = cls.instructors?.length
    ? cls.instructors
    : [{ slot: 'P1', name: cls.facilitator_name || 'Facilitator' }];

  instructorScores.value = instructors.map((inst, idx) => {
    const prev = existing?.instructor_scores?.[idx];
    return {
      slot: inst.slot,
      name: inst.name,
      scores: prev?.scores && prev.scores.length === 3 ? [...prev.scores] : [4, 4, 4],
    };
  });
  evalFeedback.value = existing?.feedback_notes || '';
}

async function handleSubmitEvaluationForm() {
  if (!evalClass.value) return;
  try {
    await submitEvaluationMutation.mutateAsync({
      enrollmentId: evalClass.value.id,
      material_scores: materialScores.value,
      instructor_scores: instructorScores.value,
      committee_scores: committeeScores.value,
      feedback_notes: evalFeedback.value.trim() || undefined,
    });
    evalClass.value = null;
    notifySuccess(
      l('Thank you! Your training evaluation has been saved.', 'Terima kasih! Evaluasi pelatihan Anda berhasil disimpan.')
    );
  } catch {
    notifyError(
      l('Failed to submit course evaluation.', 'Gagal menyimpan evaluasi pelatihan.')
    );
  }
}

function openCommitmentModal(cls: EnrolledClass) {
  commitmentClass.value = cls;
  commitmentAgreed.value = Boolean(cls.commitment_signed_at);
}

async function handleSignCommitmentSubmit() {
  if (!commitmentClass.value || !commitmentAgreed.value) return;
  try {
    await signCommitmentMutation.mutateAsync({ enrollmentId: commitmentClass.value.id });
    commitmentClass.value = null;
    notifySuccess(
      l('E-Commitment Letter signed digitally.', 'Surat Komitmen Elektronik berhasil ditandatangani.')
    );
  } catch {
    notifyError(
      l('Failed to sign E-Commitment Letter.', 'Gagal menandatangani Surat Komitmen.')
    );
  }
}

function formatLeaveLabel(status: string) {
  if (status === 'Absent - Sick') return l('Sick Leave (Medical Note)', 'Izin Sakit (Surat Dokter)');
  if (status === 'Absent - Business') return l('Official Business Duty', 'Tugas Dinas');
  if (status === 'Absent - Maternity') return l('Maternity Leave', 'Cuti Melahirkan');
  if (status === 'Absent - Busy') return l('Operational Conflict', 'Bentrok Pekerjaan');
  return status;
}

function getDeltaPct(cls: EnrolledClass): number | null {
  if (cls.pre_test_score !== null && cls.post_test_score !== null && cls.pre_test_score > 0) {
    return Math.round(((cls.post_test_score - cls.pre_test_score) / cls.pre_test_score) * 100);
  }
  return null;
}

function printPage() {
  window.print();
}
</script>

<template>
  <div class="min-h-screen bg-[#f4f6f5] text-gray-900 flex flex-col font-sans selection:bg-[#0067AC] selection:text-white pb-20 md:pb-6">
    <!-- Top Offline PWA Alert -->
    <div v-if="!isOnline" class="bg-amber-600 text-white text-xs px-4 py-2 flex items-center justify-center gap-2 sticky top-0 z-50 shadow-sm animate-pulse">
      <WifiOff class="w-4 h-4" />
      <span>{{ l('Offline Mode Active — You can still view saved materials & schedules.', 'Mode Luring Aktif — Anda tetap dapat melihat materi & jadwal yang tersimpan.') }}</span>
    </div>

    <!-- Mobile Top Navbar -->
    <header class="bg-white px-4 py-3 border-b border-gray-100 sticky top-0 z-40 shadow-2xs relative overflow-hidden">
      <div class="absolute right-0 top-0 bottom-0 w-48 pointer-events-none overflow-hidden opacity-20">
        <svg class="w-full h-full object-cover" viewBox="0 0 200 50" fill="none" preserveAspectRatio="none">
          <path d="M 30 50 C 80 50 110 5 200 0 L 200 50 Z" fill="#00A0E9" />
          <path d="M 80 50 C 120 50 150 12 200 4 L 200 50 Z" fill="#0067AC" />
        </svg>
      </div>

      <div class="max-w-4xl mx-auto flex items-center justify-between relative z-10">
        <div class="flex items-center gap-3">
          <img src="/images/bws-logo-primary.png" alt="Bank Woori Saudara" class="h-8 w-auto object-contain" />
          <div class="h-6 w-px bg-slate-200 hidden sm:block"></div>
          <div>
            <div class="flex items-center gap-1.5">
              <span class="font-extrabold text-sm tracking-tight text-[#002855]">LIS</span>
              <span class="bg-[#EBF4FC] text-[#0067AC] text-[9px] font-bold px-1.5 py-0.2 rounded-full border border-blue-200">
                {{ l('Learning Portal', 'Portal Belajar') }}
              </span>
            </div>
            <p class="text-[10px] text-gray-400">Learning Integrated System</p>
          </div>
        </div>

        <div class="flex items-center gap-2">
          <LanguageSwitcher compact />

          <button
            type="button"
            @click="refetch()"
            class="w-8 h-8 rounded-full bg-[#f4f6f5] hover:bg-blue-50 hover:text-[#0067AC] text-gray-500 flex items-center justify-center transition cursor-pointer"
            :title="l('Sync Data', 'Sinkronkan Data')"
          >
            <RefreshCw class="w-3.5 h-3.5" :class="{ 'animate-spin text-[#0067AC]': isFetching }" />
          </button>

          <a
            :href="opsPortalUrl"
            class="hidden sm:inline-flex items-center gap-1 px-3 py-1.5 rounded-full bg-gray-100 hover:bg-gray-200 text-xs font-semibold text-gray-700 transition"
            :title="l('Open Admin Portal', 'Buka Portal Admin')"
          >
            <span>{{ l('Admin Portal', 'Portal Admin') }} &rarr;</span>
          </a>

          <button
            type="button"
            @click="handleLogoutClick"
            class="w-8 h-8 rounded-full bg-[#f4f6f5] hover:bg-rose-50 hover:text-rose-600 text-gray-500 flex items-center justify-center transition cursor-pointer"
            :title="l('Sign Out', 'Keluar')"
          >
            <LogOut class="w-4 h-4" />
          </button>
        </div>
      </div>
    </header>

    <!-- Main Content -->
    <main class="max-w-4xl mx-auto px-4 py-4 w-full flex-1 flex flex-col gap-4">
      <div v-if="toastMsg" class="bg-[#EBF4FC] border border-blue-200 text-[#0067AC] px-4 py-2.5 rounded-2xl text-xs flex items-center justify-between shadow-2xs">
        <span class="flex items-center gap-2">
          <CheckCircle class="w-4 h-4 shrink-0" />
          <span>{{ toastMsg }}</span>
        </span>
        <button type="button" @click="toastMsg = ''" class="font-bold cursor-pointer">&times;</button>
      </div>

      <div v-if="toastError" class="bg-rose-50 border border-rose-200 text-rose-700 px-4 py-2.5 rounded-2xl text-xs flex items-center justify-between shadow-2xs">
        <span>{{ toastError }}</span>
        <button type="button" @click="toastError = ''" class="font-bold cursor-pointer">&times;</button>
      </div>

      <!-- Employee Profile & Learning Hours Card -->
      <div class="bg-white rounded-3xl p-5 shadow-sm border border-gray-100 flex flex-col gap-4">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
          <div class="flex items-center gap-3">
            <div class="w-12 h-12 rounded-2xl bg-[#EBF4FC] text-[#0067AC] flex items-center justify-center font-black text-lg border border-blue-200 shrink-0">
              {{ currentUser?.name ? currentUser.name[0] : 'U' }}
            </div>
            <div>
              <h2 class="font-bold text-base text-gray-900 leading-tight">
                {{ currentUser?.name || l('Bank Woori Saudara Employee', 'Pegawai Bank Woori Saudara') }}
              </h2>
              <p class="text-xs text-gray-400 mt-0.5">
                <span class="font-mono text-[#0067AC] font-semibold">{{ currentUser?.nik || 'NIK-BWS' }}</span> • {{ currentUser?.department || l('Branch Office', 'Kantor Cabang') }}
              </p>
            </div>
          </div>

          <div class="flex items-center gap-2 flex-wrap self-start sm:self-auto">
            <span v-if="isPreviewMode" class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-[11px] font-semibold bg-amber-50 text-amber-800 border border-amber-200">
              {{ l('Admin Preview Mode', 'Mode Pratinjau Admin') }}
            </span>
            <span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-xs font-semibold bg-[#EBF4FC] text-[#0067AC]">
              <ShieldCheck class="w-3.5 h-3.5" />
              <span>{{ l('20-Hour Annual Target', 'Target 20 Jam / Tahun') }}</span>
            </span>
          </div>
        </div>

        <div class="p-4 rounded-2xl bg-[#f8faf9] border border-gray-100 space-y-2">
          <div class="flex items-center justify-between text-xs">
            <span class="font-semibold text-gray-700 flex items-center gap-1.5">
              <Clock class="w-3.5 h-3.5 text-[#0067AC]" />
              {{ l('2026 Accumulated Training Hours:', 'Akumulasi Jam Pelatihan 2026:') }}
            </span>
            <span class="font-mono font-bold text-gray-900">
              {{ completedHours }} / {{ targetHours }} {{ l('Hrs', 'Jam') }}
            </span>
          </div>

          <div class="w-full bg-gray-200 rounded-full h-2.5 overflow-hidden">
            <div
              class="bg-[#0067AC] h-2.5 rounded-full transition-all duration-500"
              :style="{ width: `${progressPercentage}%` }"
            ></div>
          </div>

          <p class="text-[10px] text-gray-400 text-right">
            {{ l('Achieved', 'Tercapai') }} <strong>{{ progressPercentage }}%</strong> {{ l('of annual target', 'dari target tahunan') }}
          </p>
        </div>
      </div>

      <!-- Navigation Tabs -->
      <div class="flex items-center gap-2 border-b border-gray-200 pb-1 overflow-x-auto">
        <button
          type="button"
          @click="activeTab = 'classes'"
          class="px-4 py-2 rounded-full text-xs font-semibold transition flex items-center gap-1.5 shrink-0 cursor-pointer"
          :class="activeTab === 'classes' ? 'bg-[#0067AC] text-white shadow-xs' : 'text-gray-600 hover:bg-white'"
        >
          <Calendar class="w-3.5 h-3.5" />
          <span>{{ l('My Classes', 'Kelas Saya') }} ({{ enrolledClasses.length }})</span>
        </button>

        <button
          type="button"
          @click="activeTab = 'tasks'"
          class="px-4 py-2 rounded-full text-xs font-semibold transition flex items-center gap-1.5 shrink-0 cursor-pointer"
          :class="activeTab === 'tasks' ? 'bg-[#0067AC] text-white shadow-xs' : 'text-gray-600 hover:bg-white'"
        >
          <FileText class="w-3.5 h-3.5" />
          <span>{{ l('Assignments', 'Penugasan') }} ({{ tasks.length }})</span>
        </button>

        <button
          type="button"
          @click="activeTab = 'certificates'"
          class="px-4 py-2 rounded-full text-xs font-semibold transition flex items-center gap-1.5 shrink-0 cursor-pointer"
          :class="activeTab === 'certificates' ? 'bg-[#0067AC] text-white shadow-xs' : 'text-gray-600 hover:bg-white'"
        >
          <Award class="w-3.5 h-3.5" />
          <span>{{ l('Digital Certificates', 'Sertifikat Digital') }}</span>
        </button>
      </div>

      <!-- Loading Skeleton -->
      <div v-if="isLoading" class="space-y-3">
        <div class="h-28 bg-white rounded-3xl animate-pulse border border-gray-100"></div>
        <div class="h-28 bg-white rounded-3xl animate-pulse border border-gray-100"></div>
      </div>

      <!-- TAB 1: CLASSES -->
      <div v-else-if="activeTab === 'classes'" class="space-y-4">
        <div v-if="enrolledClasses.length === 0" class="bg-white rounded-3xl p-8 text-center text-gray-400 border border-gray-100">
          <BookOpen class="w-10 h-10 mx-auto text-gray-300 mb-2" />
          <p class="font-semibold text-gray-700 text-sm">{{ l('No Enrolled Classes Yet', 'Belum Ada Kelas Terdaftar') }}</p>
          <p class="text-xs text-gray-400 mt-1">{{ l('You will receive a notification once HC Training registers a new training schedule.', 'Anda akan menerima notifikasi saat Pelatihan HC mendaftarkan jadwal diklat baru.') }}</p>
        </div>

        <template v-else>
          <div
            v-for="cls in enrolledClasses"
            :key="cls.id"
            class="bg-white rounded-3xl p-5 shadow-sm border border-gray-100 flex flex-col gap-4 hover:border-blue-200 transition"
          >
            <div class="flex flex-col sm:flex-row sm:items-start justify-between gap-3">
              <div class="space-y-1.5 flex-1">
                <div class="flex items-center flex-wrap gap-2">
                  <span class="font-mono text-[11px] font-bold text-[#0067AC] bg-[#EBF4FC] px-2 py-0.5 rounded-full">
                    {{ cls.class_code }} • {{ cls.batch_name }}
                  </span>
                  <span class="text-[10px] text-gray-400 uppercase font-semibold">{{ cls.category }}</span>
                  <span v-if="cls.participant_code" class="font-mono text-[10px] text-gray-500 bg-gray-100 px-2 py-0.5 rounded-full">
                    {{ cls.participant_code }}
                  </span>
                </div>

                <h3 class="font-bold text-sm text-gray-900 leading-tight">
                  {{ cls.program_title }}
                </h3>

                <div class="flex flex-wrap items-center gap-3 text-xs text-gray-500 pt-1">
                  <span class="flex items-center gap-1">
                    <Calendar class="w-3.5 h-3.5 text-[#0067AC]" />
                    {{ cls.start_date }} {{ l('to', 's/d') }} {{ cls.end_date }}
                  </span>
                  <span class="flex items-center gap-1">
                    <MapPin class="w-3.5 h-3.5 text-rose-500" />
                    {{ cls.location }}
                  </span>
                </div>
              </div>

              <div class="flex flex-row sm:flex-col items-center sm:items-end justify-between gap-1.5">
                <span
                  class="text-xs font-semibold px-3 py-1 rounded-full inline-flex items-center gap-1.5"
                  :class="cls.completion_status === 'PASSED'
                    ? 'bg-emerald-50 text-emerald-700 border border-emerald-200'
                    : cls.completion_status === 'FAILED'
                    ? 'bg-rose-50 text-rose-700 border border-rose-200'
                    : 'bg-blue-50 text-blue-700'"
                >
                  <span
                    class="w-1.5 h-1.5 rounded-full"
                    :class="cls.completion_status === 'PASSED'
                      ? 'bg-emerald-600'
                      : cls.completion_status === 'FAILED'
                      ? 'bg-rose-500'
                      : 'bg-blue-600'"
                  ></span>
                  {{ cls.completion_status === 'PASSED'
                    ? l('Passed', 'Lulus')
                    : cls.completion_status === 'FAILED'
                    ? l('Not Passed', 'Tidak Lulus')
                    : l('Progress {pct}%', 'Progres {pct}%', { pct: cls.elapse_progress_pct }) }}
                </span>

                <span v-if="cls.leave_status" class="text-[10px] font-semibold px-2.5 py-0.5 rounded-full bg-amber-50 text-amber-800 border border-amber-200">
                  {{ formatLeaveLabel(cls.leave_status) }}
                </span>
              </div>
            </div>

            <!-- Pre-Test / Post-Test / Final Score / Attendance Strip -->
            <div class="grid grid-cols-2 sm:grid-cols-5 gap-2 bg-[#f8faf9] p-3 rounded-2xl border border-gray-100 text-xs">
              <div>
                <p class="text-[10px] text-gray-400 font-medium">{{ l('Pre-Test', 'Tes Awal') }}</p>
                <p class="font-mono font-bold text-gray-800">{{ cls.pre_test_score ?? '-' }}</p>
              </div>
              <div>
                <p class="text-[10px] text-gray-400 font-medium">{{ l('Post-Test', 'Tes Akhir') }}</p>
                <p class="font-mono font-bold text-[#0067AC]">{{ cls.post_test_score ?? '-' }}</p>
              </div>
              <div>
                <p class="text-[10px] text-gray-400 font-medium">{{ l('Gain (Δ%)', 'Peningkatan') }}</p>
                <p
                  class="font-mono font-bold flex items-center gap-0.5"
                  :class="getDeltaPct(cls) !== null && (getDeltaPct(cls) ?? 0) >= 0 ? 'text-emerald-700' : 'text-gray-600'"
                >
                  <template v-if="getDeltaPct(cls) !== null">
                    <TrendingUp class="w-3 h-3" />
                    <span>{{ (getDeltaPct(cls) ?? 0) >= 0 ? `+${getDeltaPct(cls)}%` : `${getDeltaPct(cls)}%` }}</span>
                  </template>
                  <template v-else>-</template>
                </p>
              </div>
              <div>
                <p class="text-[10px] text-gray-400 font-medium">{{ l('Final Score', 'Nilai Akhir') }}</p>
                <p class="font-mono font-bold text-gray-900">
                  {{ cls.final_score ?? '-' }}
                  <span class="text-[10px] font-normal text-gray-400">
                    (Min {{ cls.passing_grade || 70 }})
                  </span>
                </p>
              </div>
              <div>
                <p class="text-[10px] text-gray-400 font-medium">{{ l('Attendance', 'Kehadiran') }}</p>
                <p class="font-mono font-bold text-gray-800">
                  {{ cls.attendance_percentage ?? 0 }}%
                  <span class="text-[10px] font-normal text-gray-400 ml-1">
                    ({{ cls.point_add }}/{{ cls.invitation_point }})
                  </span>
                </p>
              </div>
            </div>

            <!-- Interactive Learner Action Buttons -->
            <div class="flex flex-wrap items-center gap-2 pt-2 border-t border-gray-100">
              <button
                type="button"
                @click="openEvalModal(cls)"
                class="px-3 py-1.5 rounded-full text-[11px] font-semibold inline-flex items-center gap-1.5 border transition cursor-pointer"
                :class="cls.has_evaluated
                  ? 'bg-purple-50 text-purple-700 border-purple-200 hover:bg-purple-100'
                  : 'bg-white text-gray-700 border-gray-200 hover:border-[#0067AC] hover:text-[#0067AC]'"
              >
                <Star class="w-3.5 h-3.5" />
                <span>
                  {{ cls.has_evaluated
                    ? l('Evaluated ({avg}/4)', 'Dievaluasi ({avg}/4)', { avg: cls.evaluation?.overall_avg ?? 4 })
                    : l('Course Evaluation (1–4)', 'Evaluasi Pelatihan (1–4)') }}
                </span>
              </button>

              <button
                type="button"
                @click="openCommitmentModal(cls)"
                class="px-3 py-1.5 rounded-full text-[11px] font-semibold inline-flex items-center gap-1.5 border transition cursor-pointer"
                :class="cls.commitment_signed_at
                  ? 'bg-emerald-50 text-emerald-700 border-emerald-200'
                  : 'bg-white text-gray-700 border-gray-200 hover:border-[#0067AC] hover:text-[#0067AC]'"
              >
                <FileCheck2 class="w-3.5 h-3.5" />
                <span>
                  {{ cls.commitment_signed_at
                    ? l('Commitment Signed', 'Komitmen Ditandatangani')
                    : l('Sign E-Commitment', 'Tanda Tangan Komitmen') }}
                </span>
              </button>

              <button
                type="button"
                @click="openLeaveModal(cls)"
                class="px-3 py-1.5 rounded-full text-[11px] font-semibold inline-flex items-center gap-1.5 bg-white text-gray-700 border border-gray-200 hover:border-amber-500 hover:text-amber-700 transition cursor-pointer"
              >
                <CalendarOff class="w-3.5 h-3.5" />
                <span>{{ l('Confirm Absence', 'Konfirmasi Izin') }}</span>
              </button>

              <button
                v-if="cls.materials?.length > 0"
                type="button"
                @click="materialsClass = cls"
                class="px-3 py-1.5 rounded-full text-[11px] font-semibold inline-flex items-center gap-1.5 bg-white text-[#0067AC] border border-blue-200 hover:bg-blue-50 transition cursor-pointer"
              >
                <Download class="w-3.5 h-3.5" />
                <span>{{ l('Materials', 'Materi') }} ({{ cls.materials.length }})</span>
              </button>

              <button
                v-if="cls.completion_status === 'PASSED' && cls.certificate_number"
                type="button"
                @click="selectedCert = cls"
                class="px-3 py-1.5 rounded-full text-[11px] font-semibold inline-flex items-center gap-1.5 bg-[#0067AC] text-white hover:bg-[#00528c] transition ml-auto cursor-pointer"
              >
                <Award class="w-3.5 h-3.5" />
                <span>{{ l('View Certificate', 'Lihat Sertifikat') }}</span>
              </button>
            </div>
          </div>
        </template>
      </div>

      <!-- TAB 2: TASKS -->
      <div v-else-if="activeTab === 'tasks'" class="space-y-3">
        <div v-if="tasks.length === 0" class="bg-white rounded-3xl p-8 text-center text-gray-400 border border-gray-100">
          <CheckCircle class="w-10 h-10 mx-auto text-emerald-400 mb-2" />
          <p class="font-semibold text-gray-700 text-sm">{{ l('All Assignments Completed', 'Semua Penugasan Selesai') }}</p>
        </div>

        <template v-else>
          <div
            v-for="task in tasks"
            :key="task.id"
            class="bg-white rounded-3xl p-5 shadow-sm border border-gray-100 flex flex-col sm:flex-row sm:items-center justify-between gap-3"
          >
            <div class="space-y-1">
              <span class="text-[10px] font-bold text-gray-400 uppercase tracking-wide">{{ task.class_title }}</span>
              <h3 class="font-bold text-sm text-gray-900">{{ task.title }}</h3>
              <p class="text-xs text-gray-400">{{ l('Submission Deadline:', 'Batas Pengumpulan:') }} <strong>{{ task.deadline }}</strong></p>
              <a
                v-if="task.submitted_file"
                :href="task.submitted_file"
                target="_blank"
                rel="noopener noreferrer"
                class="inline-flex items-center gap-1 text-[11px] font-semibold text-[#0067AC] hover:underline"
              >
                <Download class="w-3 h-3" />
                <span>{{ l('View Submitted Attachment', 'Lihat Berkas Terkirim') }}</span>
              </a>
              <p v-if="task.feedback" class="text-[11px] text-emerald-700 bg-emerald-50 px-2.5 py-1 rounded-xl border border-emerald-100">
                {{ l('Facilitator Note:', 'Catatan Fasilitator:') }} {{ task.feedback }}
              </p>
            </div>

            <div class="flex items-center gap-2 self-end sm:self-auto">
              <span v-if="task.grade !== null" class="font-mono text-xs font-bold text-[#0067AC] bg-[#EBF4FC] px-3 py-1 rounded-full border border-blue-200">
                {{ l('Score:', 'Nilai:') }} {{ task.grade }} / 100
              </span>
              <template v-else>
                <span v-if="task.status === 'SUBMITTED'" class="text-xs font-semibold text-blue-700 bg-blue-50 px-3 py-1 rounded-full">
                  {{ l('Submitted', 'Terkirim') }}
                </span>
                <button
                  type="button"
                  @click="openTaskUploadModal(task)"
                  class="px-4 py-1.5 rounded-full bg-[#0067AC] hover:bg-[#00528c] text-white text-xs font-semibold flex items-center gap-1.5 transition shadow-xs cursor-pointer"
                >
                  <UploadCloud class="w-3.5 h-3.5" />
                  <span>
                    {{ task.status === 'SUBMITTED'
                      ? l('Update Submission', 'Perbarui Berkas')
                      : l('Submit Action Plan', 'Kumpulkan Rencana Aksi') }}
                  </span>
                </button>
              </template>
            </div>
          </div>
        </template>
      </div>

      <!-- TAB 3: CERTIFICATES -->
      <div v-else-if="activeTab === 'certificates'" class="grid grid-cols-1 sm:grid-cols-2 gap-4">
        <div v-if="certifiedClasses.length === 0" class="sm:col-span-2 bg-white rounded-3xl p-8 text-center text-gray-400 border border-gray-100">
          <Award class="w-10 h-10 mx-auto text-gray-300 mb-2" />
          <p class="font-semibold text-gray-700 text-sm">{{ l('No Digital Certificates Issued Yet', 'Belum Ada Sertifikat Digital Terbit') }}</p>
          <p class="text-xs text-gray-400 mt-1">{{ l('Certificates become available once you pass the Post-Test and meet the 80% attendance requirement.', 'Sertifikat tersedia setelah lulus Tes Akhir dan memenuhi kehadiran minimal 80%.') }}</p>
        </div>

        <template v-else>
          <div
            v-for="c in certifiedClasses"
            :key="c.id"
            class="bg-white rounded-3xl p-5 shadow-sm border border-gray-100 flex flex-col justify-between gap-4"
          >
            <div class="flex items-start justify-between">
              <div class="w-10 h-10 rounded-2xl bg-[#EBF4FC] text-[#0067AC] flex items-center justify-center font-bold">
                <Award class="w-5 h-5" />
              </div>
              <span class="text-[10px] text-[#0067AC] bg-[#EBF4FC] px-2 py-0.5 rounded-full font-semibold">
                {{ l('Official', 'Resmi') }}
              </span>
            </div>

            <div>
              <h4 class="font-bold text-sm text-gray-900">{{ c.program_title }}</h4>
              <p class="text-xs text-gray-400 mt-0.5 font-mono">{{ c.certificate_number }}</p>
            </div>

            <div class="flex items-center justify-between pt-2 border-t border-gray-100">
              <button
                type="button"
                @click="selectedCert = c"
                class="w-full py-2 rounded-full bg-[#0067AC] hover:bg-[#00528c] text-white font-semibold text-xs transition flex items-center justify-center gap-1.5 shadow-2xs cursor-pointer"
              >
                <Printer class="w-3.5 h-3.5" />
                <span>{{ l('Open / Print E-Certificate', 'Buka / Cetak E-Sertifikat') }}</span>
              </button>
            </div>
          </div>
        </template>
      </div>
    </main>

    <!-- Modal: Action Plan Upload -->
    <div v-if="taskModal" class="fixed inset-0 z-50 overflow-y-auto flex items-center justify-center p-4">
      <div class="fixed inset-0 bg-slate-950/70 backdrop-blur-xs" @click="taskModal = null"></div>
      <form @submit.prevent="handleSubmitTaskForm" class="relative bg-white rounded-3xl max-w-lg w-full p-6 shadow-2xl border border-gray-100 flex flex-col gap-4 z-10">
        <div class="flex items-center justify-between pb-3 border-b border-gray-100">
          <div>
            <h3 class="font-bold text-sm text-gray-900">{{ l('Submit Action Learning Plan', 'Kumpulkan Rencana Aksi Pembelajaran') }}</h3>
            <p class="text-[11px] text-gray-500">{{ taskModal.title }}</p>
          </div>
          <button type="button" @click="taskModal = null" class="w-8 h-8 rounded-full bg-gray-100 flex items-center justify-center text-gray-500 cursor-pointer">
            <X class="w-4 h-4" />
          </button>
        </div>

        <div class="space-y-3 text-xs">
          <div>
            <label class="block font-semibold text-gray-700 mb-1">{{ l('Upload Action Plan Document (PDF / Office / Image, max 10MB)', 'Unggah Dokumen Rencana Aksi (PDF / Office / Gambar, maks 10MB)') }}</label>
            <input
              type="file"
              accept=".pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.jpg,.jpeg,.png"
              @change="onTaskFileChange"
              class="w-full text-xs text-gray-600 file:mr-3 file:py-1.5 file:px-3 file:rounded-xl file:border-0 file:bg-[#EBF4FC] file:text-[#0067AC] file:font-semibold"
            />
          </div>

          <div>
            <label class="block font-semibold text-gray-700 mb-1">{{ l('Implementation Summary / Notes', 'Ringkasan Implementasi / Catatan') }}</label>
            <textarea
              v-model="taskNotes"
              rows="3"
              :placeholder="l('Describe planned workplace application or key takeaways...', 'Jelaskan rencana penerapan di unit kerja Anda...')"
              class="w-full rounded-2xl border border-gray-200 p-3 text-xs focus:border-[#0067AC] focus:outline-none"
            ></textarea>
          </div>
        </div>

        <div class="flex items-center justify-end gap-2 pt-2 border-t border-gray-100">
          <button type="button" @click="taskModal = null" class="px-4 py-2 rounded-full bg-gray-100 text-xs font-semibold text-gray-600 cursor-pointer">
            {{ l('Cancel', 'Batal') }}
          </button>
          <button
            type="submit"
            :disabled="submitTaskMutation.isPending.value"
            class="px-5 py-2 rounded-full bg-[#0067AC] hover:bg-[#00528c] text-white text-xs font-semibold disabled:opacity-50 cursor-pointer"
          >
            {{ submitTaskMutation.isPending.value ? l('Uploading...', 'Mengunggah...') : l('Submit Assignment', 'Kirim Tugas') }}
          </button>
        </div>
      </form>
    </div>

    <!-- Modal: Leave / Absence Confirmation -->
    <div v-if="leaveClass" class="fixed inset-0 z-50 overflow-y-auto flex items-center justify-center p-4">
      <div class="fixed inset-0 bg-slate-950/70 backdrop-blur-xs" @click="leaveClass = null"></div>
      <form @submit.prevent="handleSubmitLeaveForm" class="relative bg-white rounded-3xl max-w-lg w-full p-6 shadow-2xl border border-gray-100 flex flex-col gap-4 z-10">
        <div class="flex items-center justify-between pb-3 border-b border-gray-100">
          <div>
            <h3 class="font-bold text-sm text-gray-900">{{ l('Absence Confirmation & Supporting Document', 'Konfirmasi Ketidakhadiran & Dokumen Pendukung') }}</h3>
            <p class="text-[11px] text-gray-500">{{ leaveClass.program_title }} • {{ leaveClass.class_code }}</p>
          </div>
          <button type="button" @click="leaveClass = null" class="w-8 h-8 rounded-full bg-gray-100 flex items-center justify-center text-gray-500 cursor-pointer">
            <X class="w-4 h-4" />
          </button>
        </div>

        <div class="space-y-3 text-xs">
          <div>
            <label class="block font-semibold text-gray-700 mb-1">{{ l('Absence Category', 'Kategori Ketidakhadiran') }}</label>
            <select
              v-model="leaveStatus"
              class="w-full rounded-xl border border-gray-200 px-3 py-2 text-xs bg-white focus:border-[#0067AC] focus:outline-none"
            >
              <option value="Absent - Sick">{{ l('Sick Leave (With Medical Note)', 'Sakit (Dengan Surat Dokter)') }}</option>
              <option value="Absent - Business">{{ l('Official Business Duty (Confirmed by Supervisor)', 'Tugas Dinas (Terkonfirmasi Pejabat)') }}</option>
              <option value="Absent - Maternity">{{ l('Maternity Leave (Confirmed)', 'Cuti Melahirkan (Terkonfirmasi)') }}</option>
              <option value="Absent - Busy">{{ l('Operational Conflict / Busy', 'Bentrok Pekerjaan / Sibuk') }}</option>
            </select>
          </div>

          <div>
            <label class="block font-semibold text-gray-700 mb-1">{{ l('Supporting Letter / Medical Certificate (Optional, max 5MB)', 'Surat Keterangan Dokter / Surat Tugas (Opsional, maks 5MB)') }}</label>
            <input
              type="file"
              accept=".pdf,.jpg,.jpeg,.png,.doc,.docx"
              @change="onLeaveAttachmentChange"
              class="w-full text-xs text-gray-600 file:mr-3 file:py-1.5 file:px-3 file:rounded-xl file:border-0 file:bg-[#EBF4FC] file:text-[#0067AC] file:font-semibold"
            />
          </div>

          <div>
            <label class="block font-semibold text-gray-700 mb-1">{{ l('Explanation Notes', 'Keterangan Tambahan') }}</label>
            <textarea
              v-model="leaveNotes"
              rows="3"
              :placeholder="l('Provide reason for absence...', 'Tuliskan alasan ketidakhadiran Anda...')"
              class="w-full rounded-2xl border border-gray-200 p-3 text-xs focus:border-[#0067AC] focus:outline-none"
            ></textarea>
          </div>
        </div>

        <div class="flex items-center justify-end gap-2 pt-2 border-t border-gray-100">
          <button type="button" @click="leaveClass = null" class="px-4 py-2 rounded-full bg-gray-100 text-xs font-semibold text-gray-600 cursor-pointer">
            {{ l('Cancel', 'Batal') }}
          </button>
          <button
            type="submit"
            :disabled="submitLeaveMutation.isPending.value"
            class="px-5 py-2 rounded-full bg-[#0067AC] hover:bg-[#00528c] text-white text-xs font-semibold disabled:opacity-50 cursor-pointer"
          >
            {{ submitLeaveMutation.isPending.value ? l('Submitting...', 'Mengirim...') : l('Submit Confirmation', 'Kirim Konfirmasi') }}
          </button>
        </div>
      </form>
    </div>

    <!-- Modal: List Evl Kirkpatrick L1 Evaluation (Scale 1-4) -->
    <div v-if="evalClass" class="fixed inset-0 z-50 overflow-y-auto flex items-center justify-center p-4">
      <div class="fixed inset-0 bg-slate-950/70 backdrop-blur-xs" @click="evalClass = null"></div>
      <form @submit.prevent="handleSubmitEvaluationForm" class="relative bg-white rounded-3xl max-w-2xl w-full p-6 shadow-2xl border border-gray-100 flex flex-col gap-4 z-10 max-h-[90vh] overflow-y-auto">
        <div class="flex items-center justify-between pb-3 border-b border-gray-100">
          <div>
            <h3 class="font-bold text-sm text-gray-900">{{ l('Training Delivery Evaluation (Scale 1–4)', 'Evaluasi Penyelenggaraan Pelatihan (Skala 1–4)') }}</h3>
            <p class="text-[11px] text-gray-500">{{ evalClass.program_title }} • 1 = {{ l('Poor', 'Kurang') }}, 4 = {{ l('Excellent', 'Sangat Baik') }}</p>
          </div>
          <button type="button" @click="evalClass = null" class="w-8 h-8 rounded-full bg-gray-100 flex items-center justify-center text-gray-500 cursor-pointer">
            <X class="w-4 h-4" />
          </button>
        </div>

        <div class="space-y-4 text-xs">
          <!-- Material Section -->
          <div class="p-4 rounded-2xl bg-[#f8fafc] border border-gray-200 space-y-3">
            <h4 class="font-bold text-[#002855]">{{ l('1. Training Material Quality', '1. Kualitas Materi Pelatihan') }}</h4>
            <div
              v-for="(q, idx) in (evalCatalog?.material || [])"
              :key="q.code"
              class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 bg-white p-3 rounded-xl border border-gray-100"
            >
              <span class="text-gray-700 font-medium">{{ idx + 1 }}. {{ locale === 'en' ? q.label_en : q.label_id }}</span>
              <div class="flex items-center gap-1.5">
                <button
                  v-for="val in [1, 2, 3, 4]"
                  :key="val"
                  type="button"
                  @click="materialScores[idx] = val"
                  class="w-8 h-8 rounded-xl text-xs font-bold border transition cursor-pointer"
                  :class="(materialScores[idx] ?? 4) === val
                    ? 'bg-[#0067AC] text-white border-[#0067AC] shadow-xs'
                    : 'bg-white text-gray-600 border-gray-200 hover:border-[#0067AC]'"
                >
                  {{ val }}
                </button>
              </div>
            </div>
          </div>

          <!-- Instructors Section (P1..P15) -->
          <div class="p-4 rounded-2xl bg-[#f8fafc] border border-gray-200 space-y-3">
            <h4 class="font-bold text-[#002855]">{{ l('2. Instructors / Facilitators', '2. Pengajar / Fasilitator') }}</h4>
            <div
              v-for="inst in instructorScores"
              :key="inst.slot"
              class="bg-white p-3 rounded-xl border border-gray-200 space-y-2.5"
            >
              <p class="font-bold text-[#0067AC]">
                {{ inst.slot }} — {{ inst.name }}
              </p>
              <div
                v-for="(q, qIdx) in (evalCatalog?.instructor || [])"
                :key="q.code"
                class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 pt-1 border-t border-gray-100"
              >
                <span class="text-gray-700">{{ qIdx + 1 }}. {{ locale === 'en' ? q.label_en : q.label_id }}</span>
                <div class="flex items-center gap-1.5">
                  <button
                    v-for="val in [1, 2, 3, 4]"
                    :key="val"
                    type="button"
                    @click="inst.scores[qIdx] = val"
                    class="w-8 h-8 rounded-xl text-xs font-bold border transition cursor-pointer"
                    :class="(inst.scores[qIdx] ?? 4) === val
                      ? 'bg-[#0067AC] text-white border-[#0067AC] shadow-xs'
                      : 'bg-white text-gray-600 border-gray-200 hover:border-[#0067AC]'"
                  >
                    {{ val }}
                  </button>
                </div>
              </div>
            </div>
          </div>

          <!-- Committee Section -->
          <div class="p-4 rounded-2xl bg-[#f8fafc] border border-gray-200 space-y-3">
            <h4 class="font-bold text-[#002855]">{{ l('3. Organizing Committee Support', '3. Dukungan Kepanitiaan') }}</h4>
            <div
              v-for="(q, idx) in (evalCatalog?.committee || [])"
              :key="q.code"
              class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 bg-white p-3 rounded-xl border border-gray-100"
            >
              <span class="text-gray-700 font-medium">{{ idx + 1 }}. {{ locale === 'en' ? q.label_en : q.label_id }}</span>
              <div class="flex items-center gap-1.5">
                <button
                  v-for="val in [1, 2, 3, 4]"
                  :key="val"
                  type="button"
                  @click="committeeScores[idx] = val"
                  class="w-8 h-8 rounded-xl text-xs font-bold border transition cursor-pointer"
                  :class="(committeeScores[idx] ?? 4) === val
                    ? 'bg-[#0067AC] text-white border-[#0067AC] shadow-xs'
                    : 'bg-white text-gray-600 border-gray-200 hover:border-[#0067AC]'"
                >
                  {{ val }}
                </button>
              </div>
            </div>
          </div>

          <div>
            <label class="block font-semibold text-gray-700 mb-1">{{ l('Additional Feedback & Suggestions', 'Saran & Masukan Tambahan') }}</label>
            <textarea
              v-model="evalFeedback"
              rows="2"
              :placeholder="l('Share your feedback to help improve future training sessions...', 'Bagikan masukan Anda untuk peningkatan pelatihan berikutnya...')"
              class="w-full rounded-2xl border border-gray-200 p-3 text-xs focus:border-[#0067AC] focus:outline-none"
            ></textarea>
          </div>
        </div>

        <div class="flex items-center justify-end gap-2 pt-2 border-t border-gray-100">
          <button type="button" @click="evalClass = null" class="px-4 py-2 rounded-full bg-gray-100 text-xs font-semibold text-gray-600 cursor-pointer">
            {{ l('Cancel', 'Batal') }}
          </button>
          <button
            type="submit"
            :disabled="submitEvaluationMutation.isPending.value"
            class="px-5 py-2 rounded-full bg-[#0067AC] hover:bg-[#00528c] text-white text-xs font-semibold disabled:opacity-50 cursor-pointer"
          >
            {{ submitEvaluationMutation.isPending.value ? l('Submitting...', 'Menyimpan...') : l('Submit Evaluation', 'Kirim Evaluasi') }}
          </button>
        </div>
      </form>
    </div>

    <!-- Modal: E-Commitment Letter -->
    <div v-if="commitmentClass" class="fixed inset-0 z-50 overflow-y-auto flex items-center justify-center p-4">
      <div class="fixed inset-0 bg-slate-950/70 backdrop-blur-xs" @click="commitmentClass = null"></div>
      <form @submit.prevent="handleSignCommitmentSubmit" class="relative bg-white rounded-3xl max-w-lg w-full p-6 shadow-2xl border border-gray-100 flex flex-col gap-4 z-10">
        <div class="flex items-center justify-between pb-3 border-b border-gray-100">
          <div class="flex items-center gap-2">
            <FileCheck2 class="w-5 h-5 text-[#0067AC]" />
            <h3 class="font-bold text-sm text-gray-900">{{ l('Training E-Commitment Letter', 'Surat Komitmen Elektronik Pelatihan') }}</h3>
          </div>
          <button type="button" @click="commitmentClass = null" class="w-8 h-8 rounded-full bg-gray-100 flex items-center justify-center text-gray-500 cursor-pointer">
            <X class="w-4 h-4" />
          </button>
        </div>

        <div class="p-4 rounded-2xl bg-[#f8fafc] border border-gray-200 text-xs text-gray-700 leading-relaxed space-y-2">
          <p class="font-bold text-[#002855]">{{ commitmentClass.program_title }} ({{ commitmentClass.class_code }})</p>
          <p>
            {{ l(
              'I hereby commit to attend the scheduled training sessions on time, complete all pre-test, post-test, and action learning requirements, and apply the knowledge gained to support operational excellence at Bank Woori Saudara.',
              'Saya menyatakan berkomitmen untuk mengikuti seluruh sesi pelatihan tepat waktu, menyelesaikan Tes Awal, Tes Akhir, serta Rencana Aksi Pembelajaran, dan menerapkan kompetensi yang diperoleh untuk mendukung kinerja di Bank Woori Saudara.'
            ) }}
          </p>
          <p class="font-mono text-[11px] text-gray-500 pt-1">
            {{ currentUser?.name }} ({{ currentUser?.nik }}) • {{ currentUser?.department }}
          </p>
        </div>

        <div v-if="commitmentClass.commitment_signed_at" class="p-3 rounded-xl bg-emerald-50 border border-emerald-200 text-emerald-800 text-xs font-semibold">
          {{ l('Digitally signed at:', 'Ditandatangani secara elektronik pada:') }} {{ commitmentClass.commitment_signed_at.substring(0, 19).replace('T', ' ') }}
        </div>
        <label v-else class="flex items-start gap-2 text-xs text-gray-700 cursor-pointer">
          <input
            v-model="commitmentAgreed"
            type="checkbox"
            class="mt-0.5 rounded text-[#0067AC]"
            required
          />
          <span>{{ l('I read and digitally approve this training commitment statement.', 'Saya membaca dan menyetujui pernyataan komitmen pelatihan ini secara elektronik.') }}</span>
        </label>

        <div class="flex items-center justify-end gap-2 pt-2 border-t border-gray-100">
          <button type="button" @click="commitmentClass = null" class="px-4 py-2 rounded-full bg-gray-100 text-xs font-semibold text-gray-600 cursor-pointer">
            {{ l('Close', 'Tutup') }}
          </button>
          <button
            v-if="!commitmentClass.commitment_signed_at"
            type="submit"
            :disabled="!commitmentAgreed || signCommitmentMutation.isPending.value"
            class="px-5 py-2 rounded-full bg-[#0067AC] hover:bg-[#00528c] text-white text-xs font-semibold disabled:opacity-50 cursor-pointer"
          >
            {{ signCommitmentMutation.isPending.value ? l('Signing...', 'Menandatangani...') : l('Approve & Sign', 'Setujui & Tandatangani') }}
          </button>
        </div>
      </form>
    </div>

    <!-- Modal: Course Materials -->
    <div v-if="materialsClass" class="fixed inset-0 z-50 overflow-y-auto flex items-center justify-center p-4">
      <div class="fixed inset-0 bg-slate-950/70 backdrop-blur-xs" @click="materialsClass = null"></div>
      <div class="relative bg-white rounded-3xl max-w-lg w-full p-6 shadow-2xl border border-gray-100 flex flex-col gap-4 z-10">
        <div class="flex items-center justify-between pb-3 border-b border-gray-100">
          <h3 class="font-bold text-sm text-gray-900">{{ l('Training Modules & Resources', 'Modul & Materi Pelatihan') }}</h3>
          <button type="button" @click="materialsClass = null" class="w-8 h-8 rounded-full bg-gray-100 flex items-center justify-center text-gray-500 cursor-pointer">
            <X class="w-4 h-4" />
          </button>
        </div>
        <div class="space-y-2 text-xs">
          <a
            v-for="(mat, idx) in materialsClass.materials"
            :key="idx"
            :href="mat.url"
            target="_blank"
            rel="noopener noreferrer"
            class="p-3 rounded-2xl border border-gray-200 hover:border-[#0067AC] flex items-center justify-between gap-2 transition"
          >
            <div>
              <p class="font-bold text-gray-900">{{ mat.title }}</p>
              <p class="text-[10px] text-gray-400 uppercase">{{ mat.type }}</p>
            </div>
            <Download class="w-4 h-4 text-[#0067AC] shrink-0" />
          </a>
        </div>
      </div>
    </div>

    <!-- Digital Certificate Modal -->
    <div v-if="selectedCert" class="fixed inset-0 z-50 overflow-y-auto flex items-center justify-center p-4">
      <div class="fixed inset-0 bg-slate-950/75 backdrop-blur-xs transition-opacity" @click="selectedCert = null"></div>

      <div class="relative bg-white rounded-3xl max-w-2xl w-full p-6 shadow-2xl border border-gray-100 flex flex-col gap-4 z-10">
        <div class="flex items-center justify-between pb-3 border-b border-gray-100">
          <div class="flex items-center gap-2">
            <Award class="w-5 h-5 text-[#0067AC]" />
            <h3 class="font-bold text-base text-gray-900">{{ l('Official Bank Woori Saudara E-Certificate', 'E-Sertifikat Resmi Bank Woori Saudara') }}</h3>
          </div>
          <button
            type="button"
            @click="selectedCert = null"
            class="w-8 h-8 rounded-full bg-gray-100 hover:bg-gray-200 text-gray-500 flex items-center justify-center cursor-pointer"
          >
            &times;
          </button>
        </div>

        <div class="border-4 border-double border-[#0067AC]/30 rounded-2xl p-6 bg-gradient-to-b from-[#fbfdfc] to-white text-center space-y-3">
          <p class="text-[10px] font-bold tracking-wider text-gray-400 uppercase">PT BANK WOORI SAUDARA INDONESIA 1906, TBK</p>
          <h2 class="text-xl font-serif font-black uppercase text-gray-900">{{ l('CERTIFICATE OF COMPLETION', 'SERTIFIKAT KELULUSAN') }}</h2>
          <p class="text-[10px] font-mono text-gray-400">NO: {{ selectedCert.certificate_number }}</p>
          <p class="text-xs text-gray-500 pt-2">{{ l('Awarded to:', 'Diberikan kepada:') }}</p>
          <h3 class="text-lg font-bold text-[#0067AC]">{{ currentUser?.name }}</h3>
          <p class="text-xs text-gray-600">{{ l('For satisfactory completion of the training program:', 'Atas kelulusan memuaskan pada program:') }}</p>
          <h4 class="font-bold text-sm text-gray-900">{{ selectedCert.program_title }}</h4>
          <p v-if="selectedCert.final_score !== null" class="text-xs font-mono text-emerald-700 font-bold">
            {{ l('Final Score:', 'Nilai Akhir:') }} {{ selectedCert.final_score }} ({{ selectedCert.grade || 'C' }})
          </p>

          <div class="pt-4 flex items-center justify-center gap-2">
            <QrCode class="w-12 h-12 text-[#0067AC]" />
            <span class="text-[9px] text-gray-400 font-medium">{{ l('Official BWS Digital Verification', 'Verifikasi Digital Resmi BWS') }}</span>
          </div>
        </div>

        <div class="flex items-center justify-end gap-2 pt-2">
          <button
            type="button"
            @click="printPage"
            class="px-4 py-2 rounded-full bg-[#0067AC] hover:bg-[#00528c] text-white font-semibold text-xs transition flex items-center gap-1.5 shadow-xs cursor-pointer"
          >
            <Printer class="w-3.5 h-3.5" />
            <span>{{ l('Print Certificate Copy', 'Cetak Lembar Sertifikat') }}</span>
          </button>
        </div>
      </div>
    </div>

    <!-- Mobile Bottom Nav -->
    <nav class="md:hidden fixed bottom-0 left-0 right-0 bg-white border-t border-gray-200 px-4 py-2 flex items-center justify-around z-40 shadow-lg">
      <button
        type="button"
        @click="activeTab = 'classes'"
        class="flex flex-col items-center text-[10px] font-semibold gap-1 cursor-pointer"
        :class="activeTab === 'classes' ? 'text-[#0067AC]' : 'text-gray-400'"
      >
        <Calendar class="w-4 h-4" />
        <span>{{ l('Classes', 'Kelas') }}</span>
      </button>

      <button
        type="button"
        @click="activeTab = 'tasks'"
        class="flex flex-col items-center text-[10px] font-semibold gap-1 cursor-pointer"
        :class="activeTab === 'tasks' ? 'text-[#0067AC]' : 'text-gray-400'"
      >
        <FileText class="w-4 h-4" />
        <span>{{ l('Tasks', 'Tugas') }}</span>
      </button>

      <button
        type="button"
        @click="activeTab = 'certificates'"
        class="flex flex-col items-center text-[10px] font-semibold gap-1 cursor-pointer"
        :class="activeTab === 'certificates' ? 'text-[#0067AC]' : 'text-gray-400'"
      >
        <Award class="w-4 h-4" />
        <span>{{ l('Certificates', 'Sertifikat') }}</span>
      </button>

      <a
        :href="opsPortalUrl"
        class="flex flex-col items-center text-[10px] font-semibold gap-1 text-gray-400 hover:text-gray-700"
      >
        <User class="w-4 h-4" />
        <span>{{ l('Admin', 'Admin') }}</span>
      </a>
    </nav>
  </div>
</template>
