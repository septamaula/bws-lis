<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue';
import {
  LayoutDashboard,
  Calendar,
  Receipt,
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
  BookOpen,
  UploadCloud,
  RefreshCw,
  Star,
  CalendarOff,
  FileCheck2,
  Download,
  TrendingUp,
  Plus,
  Search,
  Eye,
  Edit2,
  Trash2,
  Image as ImageIcon,
  X,
} from 'lucide-vue-next';
import {
  useLearnerPortal,
  useJoinClass,
  useCreateTransaction,
  useUpdateTransaction,
  useDeleteTransaction,
  useSubmitTask,
  useSubmitLeaveConfirmation,
  useSubmitCourseEvaluation,
  useSignCommitment,
} from '@/composables/useLearnerData';
import type {
  DocumentationPhotoItem,
  EnrolledClass,
  LearnerTask,
  LearnerUser,
  PortalTransaction,
} from '@/types/learner';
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
const activeTab = ref<'dashboard' | 'classes' | 'transactions' | 'tasks' | 'certificates'>('dashboard');
const isOnline = ref<boolean>(navigator.onLine);
const selectedCert = ref<EnrolledClass | null>(null);
const toastMsg = ref<string>('');
const toastError = ref<string>('');

// Dashboard & History UI states
const classHistorySearch = ref<string>('');
const showAllClassHistory = ref<boolean>(false);
const trxHistorySearch = ref<string>('');
const showAllTrxHistory = ref<boolean>(false);
const previewPhoto = ref<DocumentationPhotoItem | null>(null);

// Class Info Modal & Join Class Modal
const classInfoModal = ref<EnrolledClass | null>(null);
const showJoinClassModal = ref<boolean>(false);
const joinClassCode = ref<string>('');
const joinClassError = ref<string>('');

// Create / Edit Transaction & Your Transaction Modals
interface DraftTransactionItem {
  remarks: string;
  amount: number | string;
  file: File | null;
  existing_file_url: string | null;
  existing_file_name: string | null;
}
const showTrxFormModal = ref<boolean>(false);
const editingTransaction = ref<PortalTransaction | null>(null);
const trxFormClassCode = ref<string>('');
const trxFormItems = ref<DraftTransactionItem[]>([]);
const trxFormError = ref<string>('');
const viewTrxModal = ref<PortalTransaction | null>(null);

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
const joinClassMutation = useJoinClass();
const createTransactionMutation = useCreateTransaction();
const updateTransactionMutation = useUpdateTransaction();
const deleteTransactionMutation = useDeleteTransaction();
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
const documentationPhotos = computed(() => data.value?.documentationPhotos || []);
const transactions = computed(() => data.value?.transactions || []);
const availableClasses = computed(() => data.value?.availableClasses || []);
const evalCatalog = computed(() => data.value?.evaluation_catalog);
const isPreviewMode = computed(() => Boolean(data.value?.is_preview_mode));

const completedHours = computed(() => kpis.value?.completed_hours ?? 0);
const targetHours = computed(() => kpis.value?.target_hours ?? 20);
const progressPercentage = computed(() =>
  Math.min(100, targetHours.value > 0 ? Math.round((completedHours.value / targetHours.value) * 100) : 0)
);

const attendedClassesCount = computed(() => kpis.value?.attendance_classes_present ?? 0);
const totalEnrolledCount = computed(() => enrolledClasses.value.length);
const overallAttendancePct = computed(() => kpis.value?.attendance_overall_pct ?? 0);

const upcomingClasses = computed(() => {
  const list = enrolledClasses.value.filter((c) => c.is_upcoming);
  return list.length > 0 ? list : enrolledClasses.value;
});

const ongoingTransactions = computed(() =>
  transactions.value.filter((t) => t.status === 'PENDING_APPROVAL')
);

const filteredClassHistory = computed(() => {
  const q = classHistorySearch.value.trim().toLowerCase();
  const base = !q
    ? enrolledClasses.value
    : enrolledClasses.value.filter(
        (c) =>
          c.program_title.toLowerCase().includes(q) ||
          c.class_code.toLowerCase().includes(q) ||
          c.location.toLowerCase().includes(q) ||
          c.batch_name.toLowerCase().includes(q)
      );
  return showAllClassHistory.value ? base : base.slice(0, 4);
});

const filteredTrxHistory = computed(() => {
  const q = trxHistorySearch.value.trim().toLowerCase();
  const base = !q
    ? transactions.value
    : transactions.value.filter(
        (t) =>
          t.class_name.toLowerCase().includes(q) ||
          t.class_code.toLowerCase().includes(q) ||
          t.remarks.toLowerCase().includes(q) ||
          t.trx_number.toLowerCase().includes(q)
      );
  return showAllTrxHistory.value ? base : base.slice(0, 4);
});

const trxDraftTotal = computed(() =>
  trxFormItems.value.reduce((sum, item) => sum + (Number(item.amount) || 0), 0)
);

const certifiedClasses = computed(() =>
  enrolledClasses.value.filter((c) => c.completion_status === 'PASSED' && c.certificate_number)
);

const baseUrl = import.meta.env.BASE_URL || '/';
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

function formatRupiah(amount: number): string {
  return new Intl.NumberFormat(locale.value === 'id' ? 'id-ID' : 'en-US', {
    style: 'currency',
    currency: 'IDR',
    maximumFractionDigits: 0,
  }).format(amount || 0);
}

function getClassHistoryStatusLabel(cls: EnrolledClass): { text: string; tone: string } {
  if (cls.completion_status === 'PASSED' || cls.attendance_percentage >= 80 || cls.point_add > 0) {
    return { text: l('Present', 'Hadir'), tone: 'bg-emerald-50 text-emerald-700 border border-emerald-200' };
  }
  if (cls.leave_status) {
    return { text: l('Absent', 'Tidak Hadir'), tone: 'bg-amber-50 text-amber-800 border border-amber-200' };
  }
  if (cls.is_upcoming) {
    return { text: l('Upcoming', 'Akan Datang'), tone: 'bg-blue-50 text-[#0067AC] border border-blue-200' };
  }
  return { text: l('Absent', 'Tidak Hadir'), tone: 'bg-rose-50 text-rose-700 border border-rose-200' };
}

function getTrxStatusDisplay(trx: PortalTransaction): { text: string; tone: string } {
  if (trx.status === 'APPROVED' || trx.status === 'DISBURSED') {
    return {
      text: trx.status === 'DISBURSED' ? l('Disbursed', 'Dicairkan') : l('Approved', 'Disetujui'),
      tone: 'bg-emerald-50 text-emerald-700 border border-emerald-200',
    };
  }
  if (trx.status === 'REJECTED') {
    return { text: l('Rejected', 'Ditolak'), tone: 'bg-rose-50 text-rose-700 border border-rose-200' };
  }
  return { text: l('Processed', 'Diproses'), tone: 'bg-amber-50 text-amber-800 border border-amber-200' };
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

function openJoinModal() {
  joinClassCode.value = '';
  joinClassError.value = '';
  showJoinClassModal.value = true;
}

async function handleJoinClassSubmit() {
  if (!joinClassCode.value.trim()) return;
  joinClassError.value = '';
  try {
    const res = await joinClassMutation.mutateAsync({ class_code: joinClassCode.value.trim() });
    showJoinClassModal.value = false;
    notifySuccess(
      res.message || l('Successfully joined the training class.', 'Berhasil bergabung ke kelas pelatihan.')
    );
  } catch (err: unknown) {
    const axiosErr = err as { response?: { data?: { message?: string } } };
    joinClassError.value =
      axiosErr.response?.data?.message ||
      l('Unable to join class. Check the Class ID.', 'Gagal bergabung ke kelas. Periksa kode Class ID Anda.');
  }
}

function openCreateTransactionModal(prefillClassCode = '') {
  editingTransaction.value = null;
  trxFormClassCode.value = prefillClassCode || enrolledClasses.value[0]?.class_code || '';
  trxFormItems.value = [
    { remarks: 'Meals', amount: 50000, file: null, existing_file_url: null, existing_file_name: null },
  ];
  trxFormError.value = '';
  classInfoModal.value = null;
  showTrxFormModal.value = true;
}

function openEditTransactionModal(trx: PortalTransaction) {
  editingTransaction.value = trx;
  trxFormClassCode.value = trx.class_code;
  trxFormItems.value =
    trx.items && trx.items.length > 0
      ? trx.items.map((it) => ({
          remarks: it.remarks,
          amount: it.amount,
          file: null,
          existing_file_url: it.file_url,
          existing_file_name: it.file_name,
        }))
      : [{ remarks: trx.remarks || 'Meals', amount: trx.amount, file: null, existing_file_url: trx.receipt_attachment_url, existing_file_name: null }];
  trxFormError.value = '';
  viewTrxModal.value = null;
  showTrxFormModal.value = true;
}

function addTransactionItemRow() {
  trxFormItems.value.push({
    remarks: 'Internet',
    amount: 50000,
    file: null,
    existing_file_url: null,
    existing_file_name: null,
  });
}

function removeTransactionItemRow(idx: number) {
  if (trxFormItems.value.length <= 1) return;
  trxFormItems.value.splice(idx, 1);
}

function onTrxItemFileChange(e: Event, idx: number) {
  const input = e.target as HTMLInputElement;
  trxFormItems.value[idx].file = input.files?.[0] || null;
}

async function handleSaveTransactionForm() {
  if (!trxFormClassCode.value.trim()) {
    trxFormError.value = l('Please select or enter a Class ID.', 'Harap pilih atau masukkan Class ID.');
    return;
  }
  const validItems = trxFormItems.value.filter((it) => it.remarks.trim() && Number(it.amount) >= 1000);
  if (validItems.length === 0) {
    trxFormError.value = l('Please enter at least one valid expense item (minimum Rp 1,000).', 'Minimal satu item pengeluaran valid (minimal Rp 1.000).');
    return;
  }

  trxFormError.value = '';
  try {
    const payloadItems = validItems.map((it) => ({
      remarks: it.remarks.trim(),
      amount: Number(it.amount),
      file: it.file,
      existing_file_url: it.existing_file_url,
      existing_file_name: it.existing_file_name,
    }));

    if (editingTransaction.value) {
      await updateTransactionMutation.mutateAsync({
        id: editingTransaction.value.id,
        class_code: trxFormClassCode.value.trim(),
        items: payloadItems,
      });
      notifySuccess(l('Transaction updated and resubmitted for approval.', 'Transaksi diperbarui dan dikirim ulang untuk verifikasi.'));
    } else {
      await createTransactionMutation.mutateAsync({
        class_code: trxFormClassCode.value.trim(),
        items: payloadItems,
      });
      notifySuccess(l('Transaction submitted successfully!', 'Pengajuan transaksi berhasil dikirim!'));
    }
    showTrxFormModal.value = false;
  } catch (err: unknown) {
    const axiosErr = err as { response?: { data?: { message?: string } } };
    trxFormError.value =
      axiosErr.response?.data?.message ||
      l('Failed to submit transaction.', 'Gagal mengirim pengajuan transaksi.');
  }
}

async function handleDeleteTransaction(trx: PortalTransaction) {
  try {
    await deleteTransactionMutation.mutateAsync({ id: trx.id });
    if (viewTrxModal.value?.id === trx.id) {
      viewTrxModal.value = null;
    }
    notifySuccess(l('Transaction deleted.', 'Transaksi berhasil dihapus.'));
  } catch (err: unknown) {
    const axiosErr = err as { response?: { data?: { message?: string } } };
    notifyError(
      axiosErr.response?.data?.message ||
        l('Failed to delete transaction.', 'Gagal menghapus transaksi.')
    );
  }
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

      <div class="max-w-5xl mx-auto flex items-center justify-between relative z-10">
        <div class="flex items-center gap-3">
          <img :src="`${baseUrl}images/bws-logo-primary.png`" alt="Bank Woori Saudara" class="h-8 w-auto object-contain" />
          <div class="h-6 w-px bg-slate-200 hidden sm:block"></div>
          <div>
            <div class="flex items-center gap-1.5">
              <span class="font-extrabold text-sm tracking-tight text-[#002855]">LIS</span>
              <span class="bg-[#EBF4FC] text-[#0067AC] text-[9px] font-bold px-1.5 py-0.2 rounded-full border border-blue-200">
                {{ l('Participant Portal', 'Portal Peserta') }}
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
    <main class="max-w-5xl mx-auto px-4 py-4 w-full flex-1 flex flex-col gap-4">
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

      <!-- Employee Profile & Learning Hours Strip -->
      <div class="bg-white rounded-3xl p-5 shadow-sm border border-gray-100 flex flex-col gap-4">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
          <div class="flex items-center gap-3">
            <div class="w-12 h-12 rounded-2xl bg-[#EBF4FC] text-[#0067AC] flex items-center justify-center font-black text-lg border border-blue-200 shrink-0">
              {{ currentUser?.name ? currentUser.name[0] : 'U' }}
            </div>
            <div>
              <p class="text-[11px] font-bold uppercase tracking-wider text-[#0067AC]">
                {{ l('Hi,', 'Halo,') }}
              </p>
              <h2 class="font-extrabold text-base text-[#002855] leading-tight">
                {{ currentUser?.name || l('Bank Woori Saudara Employee', 'Pegawai Bank Woori Saudara') }}
              </h2>
              <p class="text-xs text-gray-400 mt-0.5">
                <span class="font-mono text-[#0067AC] font-semibold">{{ currentUser?.nik || 'NIK-BWS' }}</span> • {{ currentUser?.department || l('Branch Office', 'Kantor Cabang') }}
              </p>
            </div>
          </div>

          <div v-if="isPreviewMode" class="flex items-center gap-2 flex-wrap self-start sm:self-auto">
            <span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-[11px] font-semibold bg-amber-50 text-amber-800 border border-amber-200">
              {{ l('Admin Preview Mode', 'Mode Pratinjau Admin') }}
            </span>
          </div>
        </div>

        <div class="p-3.5 rounded-2xl bg-[#f8faf9] border border-gray-100 space-y-2">
          <div class="flex items-center justify-between text-xs">
            <span class="font-semibold text-gray-700 flex items-center gap-1.5">
              <Clock class="w-3.5 h-3.5 text-[#0067AC]" />
              {{ l('2026 Accumulated Training Hours:', 'Akumulasi Jam Pelatihan 2026:') }}
            </span>
            <span class="font-mono font-bold text-gray-900">
              {{ completedHours }} / {{ targetHours }} {{ l('Hrs', 'Jam') }}
            </span>
          </div>

          <div class="w-full bg-gray-200 rounded-full h-2 overflow-hidden">
            <div
              class="bg-[#0067AC] h-2 rounded-full transition-all duration-500"
              :style="{ width: `${progressPercentage}%` }"
            ></div>
          </div>
        </div>
      </div>

      <!-- Navigation Tabs (Aligned to Participants Pages + Learner PWA Extras) -->
      <div class="flex items-center gap-2 border-b border-gray-200 pb-1.5 overflow-x-auto">
        <button
          type="button"
          @click="activeTab = 'dashboard'"
          class="px-4 py-2 rounded-full text-xs font-semibold transition flex items-center gap-1.5 shrink-0 cursor-pointer"
          :class="activeTab === 'dashboard' ? 'bg-[#0067AC] text-white shadow-xs' : 'text-gray-600 hover:bg-white'"
        >
          <LayoutDashboard class="w-3.5 h-3.5" />
          <span>{{ l('Dashboard', 'Beranda') }}</span>
        </button>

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
          @click="activeTab = 'transactions'"
          class="px-4 py-2 rounded-full text-xs font-semibold transition flex items-center gap-1.5 shrink-0 cursor-pointer"
          :class="activeTab === 'transactions' ? 'bg-[#0067AC] text-white shadow-xs' : 'text-gray-600 hover:bg-white'"
        >
          <Receipt class="w-3.5 h-3.5" />
          <span>{{ l('Transactions', 'Transaksi') }} ({{ transactions.length }})</span>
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
          <span>{{ l('Certificates', 'Sertifikat') }}</span>
        </button>
      </div>

      <!-- Loading Skeleton -->
      <div v-if="isLoading" class="space-y-3">
        <div class="h-28 bg-white rounded-3xl animate-pulse border border-gray-100"></div>
        <div class="h-28 bg-white rounded-3xl animate-pulse border border-gray-100"></div>
      </div>

      <!-- ================================================================ -->
      <!-- TAB 0: DASHBOARD (Participants Pages Sheet Row 2-13)             -->
      <!-- ================================================================ -->
      <div v-else-if="activeTab === 'dashboard'" class="space-y-4">
        <!-- Top Split: Your Attendance Status & Documentation -->
        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
          <!-- Your Attendance Status -->
          <div class="bg-white rounded-3xl p-5 shadow-sm border border-gray-100 flex flex-col justify-between gap-4">
            <div class="flex items-center justify-between">
              <h3 class="text-xs font-extrabold uppercase tracking-wider text-[#002855]">
                {{ l('Your Attendance Status', 'Status Kehadiran Anda') }}
              </h3>
              <span class="text-[10px] font-bold px-2.5 py-0.5 rounded-full bg-[#EBF4FC] text-[#0067AC]">
                {{ l('Attendance Summary', 'Ringkasan Kehadiran') }}
              </span>
            </div>

            <div class="grid grid-cols-2 gap-3">
              <div class="p-4 rounded-2xl bg-[#f8fafc] border border-gray-100 text-center">
                <p class="text-2xl font-black text-[#002855]">
                  {{ attendedClassesCount }} <span class="text-sm font-bold text-gray-400">{{ l('of', 'dari') }} {{ totalEnrolledCount }}</span>
                </p>
                <p class="text-[11px] font-semibold text-gray-500 mt-0.5">{{ l('Classes', 'Kelas') }}</p>
              </div>
              <div class="p-4 rounded-2xl bg-[#EBF4FC]/60 border border-blue-100 text-center">
                <p class="text-2xl font-black font-mono text-[#0067AC]">{{ overallAttendancePct }}%</p>
                <p class="text-[11px] font-semibold text-[#0067AC] mt-0.5">{{ l('Attendance Rate', 'Tingkat Kehadiran') }}</p>
              </div>
            </div>
          </div>

          <!-- Documentation Photos (DB Doc) -->
          <div class="bg-white rounded-3xl p-5 shadow-sm border border-gray-100 flex flex-col justify-between gap-3">
            <div class="flex items-center justify-between">
              <h3 class="text-xs font-extrabold uppercase tracking-wider text-[#002855]">
                {{ l('Documentation', 'Dokumentasi Kegiatan') }}
              </h3>
              <span class="text-[11px] text-gray-400 font-medium">
                {{ documentationPhotos.length }} {{ l('Photos', 'Foto') }}
              </span>
            </div>

            <div v-if="documentationPhotos.length === 0" class="flex-1 flex flex-col items-center justify-center py-5 rounded-2xl bg-[#f8fafc] border border-dashed border-gray-200 text-gray-400 text-xs">
              <ImageIcon class="w-6 h-6 text-gray-300 mb-1" />
              <span>{{ l('No class documentation photos uploaded yet.', 'Belum ada foto dokumentasi kelas.') }}</span>
            </div>

            <div v-else class="grid grid-cols-2 gap-2.5">
              <button
                v-for="(photo, pIdx) in documentationPhotos.slice(0, 2)"
                :key="pIdx"
                type="button"
                @click="previewPhoto = photo"
                class="group relative h-24 rounded-2xl overflow-hidden border border-gray-200 bg-gray-100 cursor-pointer text-left"
              >
                <img :src="photo.url" :alt="photo.title" class="w-full h-full object-cover group-hover:scale-105 transition duration-300" />
                <div class="absolute inset-x-0 bottom-0 bg-gradient-to-t from-black/70 to-transparent p-2">
                  <p class="text-[10px] font-bold text-white truncate">{{ photo.class_name || photo.title }}</p>
                </div>
              </button>
            </div>
          </div>
        </div>

        <!-- Bottom Split: Upcoming Classes & On Going Transaction -->
        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
          <!-- Upcoming Classes -->
          <div class="bg-white rounded-3xl p-5 shadow-sm border border-gray-100 flex flex-col justify-between gap-3">
            <div class="flex items-center justify-between">
              <h3 class="text-xs font-extrabold uppercase tracking-wider text-[#002855]">
                {{ l('Upcoming Classes', 'Kelas Mendatang') }}
              </h3>
              <button
                type="button"
                @click="activeTab = 'classes'"
                class="text-[11px] font-bold text-[#0067AC] hover:underline cursor-pointer"
              >
                {{ l('View More >>', 'Selengkapnya >>') }}
              </button>
            </div>

            <div v-if="upcomingClasses.length === 0" class="py-6 text-center text-xs text-gray-400 bg-[#f8fafc] rounded-2xl">
              {{ l('No upcoming classes yet.', 'Belum ada kelas mendatang.') }}
            </div>

            <div v-else class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
              <button
                v-for="cls in upcomingClasses.slice(0, 4)"
                :key="cls.id"
                type="button"
                @click="classInfoModal = cls"
                class="p-3 rounded-2xl bg-[#EBF4FC]/50 hover:bg-[#EBF4FC] border border-blue-100 text-left transition cursor-pointer space-y-1"
              >
                <p class="font-bold text-xs text-[#002855] line-clamp-1">{{ cls.program_title }}</p>
                <p class="text-[10px] font-mono text-[#0067AC]">{{ cls.start_date }} • {{ cls.class_code }}</p>
                <p class="text-[10px] text-gray-500 truncate">{{ cls.location }}</p>
              </button>
            </div>
          </div>

          <!-- On Going Transaction -->
          <div class="bg-white rounded-3xl p-5 shadow-sm border border-gray-100 flex flex-col justify-between gap-3">
            <div class="flex items-center justify-between">
              <h3 class="text-xs font-extrabold uppercase tracking-wider text-[#002855]">
                {{ l('Ongoing Transactions', 'Transaksi Berjalan') }}
              </h3>
              <button
                type="button"
                @click="activeTab = 'transactions'"
                class="text-[11px] font-bold text-[#0067AC] hover:underline cursor-pointer"
              >
                {{ l('View More >>', 'Selengkapnya >>') }}
              </button>
            </div>

            <div v-if="ongoingTransactions.length === 0" class="py-6 text-center text-xs text-gray-400 bg-[#f8fafc] rounded-2xl">
              {{ l('No ongoing expense claims.', 'Belum ada pengajuan klaim yang berjalan.') }}
            </div>

            <div v-else class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
              <button
                v-for="trx in ongoingTransactions.slice(0, 4)"
                :key="trx.id"
                type="button"
                @click="viewTrxModal = trx"
                class="p-3 rounded-2xl bg-[#f8fafc] hover:bg-blue-50/50 border border-gray-200 text-left transition cursor-pointer space-y-1"
              >
                <p class="font-bold text-xs text-gray-900 line-clamp-1">{{ trx.class_name }}</p>
                <p class="font-mono text-xs font-extrabold text-[#0067AC]">{{ formatRupiah(trx.amount) }}</p>
                <p class="text-[10px] text-gray-500 truncate">{{ trx.remarks }}</p>
              </button>
            </div>
          </div>
        </div>
      </div>

      <!-- ================================================================ -->
      <!-- TAB 1: MY CLASSES (Participants Pages Sheet Row 15-30 + Cards)   -->
      <!-- ================================================================ -->
      <div v-else-if="activeTab === 'classes'" class="space-y-4">
        <!-- Join Class Bar -->
        <div class="bg-white rounded-3xl p-4 shadow-sm border border-gray-100 flex flex-col sm:flex-row items-start sm:items-center justify-between gap-3">
          <div>
            <h3 class="text-sm font-extrabold text-[#002855]">{{ l('My Classes & Attendance', 'Daftar Kelas & Kehadiran') }}</h3>
            <p class="text-[11px] text-gray-500">{{ l('View upcoming training, join a class batch using Class ID, or manage class activities.', 'Lihat kelas mendatang, gabung kelas dengan Class ID, atau kelola aktivitas kelas.') }}</p>
          </div>
          <button
            type="button"
            @click="openJoinModal"
            class="px-4 py-2 rounded-full bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold shadow-xs transition flex items-center gap-1.5 cursor-pointer shrink-0"
          >
            <Plus class="w-3.5 h-3.5" />
            <span>{{ l('Join Class', 'Gabung Kelas') }}</span>
          </button>
        </div>

        <!-- Enrolled Classes Cards -->
        <div v-if="enrolledClasses.length === 0" class="bg-white rounded-3xl p-8 text-center text-gray-400 border border-gray-100">
          <BookOpen class="w-10 h-10 mx-auto text-gray-300 mb-2" />
          <p class="font-semibold text-gray-700 text-sm">{{ l('No Enrolled Classes Yet', 'Belum Ada Kelas Terdaftar') }}</p>
          <p class="text-xs text-gray-400 mt-1">{{ l('Click Join Class and enter a Class ID, or wait for HC Training enrollment.', 'Klik Gabung Kelas dan masukkan Class ID, atau tunggu pendaftaran dari Pelatihan HC.') }}</p>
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
                @click="classInfoModal = cls"
                class="px-3 py-1.5 rounded-full text-[11px] font-semibold inline-flex items-center gap-1.5 bg-white text-gray-700 border border-gray-200 hover:border-[#0067AC] hover:text-[#0067AC] transition cursor-pointer"
              >
                <Eye class="w-3.5 h-3.5" />
                <span>{{ l('Class Info', 'Info Kelas') }}</span>
              </button>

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

          <!-- Class's History Table (Participants Pages Row 22-30) -->
          <div class="bg-white rounded-3xl p-5 shadow-sm border border-gray-100 space-y-3">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
              <h4 class="text-sm font-extrabold text-[#002855]">{{ l("Class History", "Riwayat Kelas") }}</h4>
              <div class="relative w-full sm:w-64">
                <Search class="w-3.5 h-3.5 text-gray-400 absolute left-3 top-2.5 pointer-events-none" />
                <input
                  v-model="classHistorySearch"
                  type="text"
                  :placeholder="l('Search class, code, or location...', 'Cari kelas, kode, atau lokasi...')"
                  class="w-full bg-[#f8fafc] border border-gray-200 rounded-xl pl-8 pr-3 py-2 text-xs focus:outline-none focus:border-[#0067AC]"
                />
              </div>
            </div>

            <div class="overflow-x-auto border border-gray-100 rounded-2xl">
              <table class="w-full text-left text-xs">
                <thead class="bg-gray-50/80 text-gray-600 font-bold border-b border-gray-100">
                  <tr>
                    <th class="py-2.5 px-3 whitespace-nowrap">{{ l('Class Name', 'Nama Kelas') }}</th>
                    <th class="py-2.5 px-3 whitespace-nowrap">{{ l('Date', 'Tanggal') }}</th>
                    <th class="py-2.5 px-3 whitespace-nowrap">{{ l('Location', 'Lokasi') }}</th>
                    <th class="py-2.5 px-3 text-center whitespace-nowrap">{{ l('Status', 'Status') }}</th>
                    <th class="py-2.5 px-3 text-center whitespace-nowrap">{{ l('Action', 'Aksi') }}</th>
                  </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                  <tr v-for="cls in filteredClassHistory" :key="cls.id" class="hover:bg-gray-50/50">
                    <td class="py-2.5 px-3">
                      <p class="font-bold text-gray-900">{{ cls.program_title }}</p>
                      <p class="font-mono text-[10px] text-[#0067AC]">{{ cls.class_code }} • {{ cls.batch_name }}</p>
                    </td>
                    <td class="py-2.5 px-3 whitespace-nowrap text-gray-600">{{ cls.start_date }} - {{ cls.end_date }}</td>
                    <td class="py-2.5 px-3 text-gray-600">{{ cls.location }}</td>
                    <td class="py-2.5 px-3 text-center whitespace-nowrap">
                      <span class="px-2.5 py-0.5 rounded-full text-[10px] font-bold" :class="getClassHistoryStatusLabel(cls).tone">
                        {{ getClassHistoryStatusLabel(cls).text }}
                      </span>
                    </td>
                    <td class="py-2.5 px-3 text-center whitespace-nowrap">
                      <button
                        type="button"
                        @click="classInfoModal = cls"
                        class="text-[#0067AC] hover:underline font-bold cursor-pointer"
                      >
                        {{ l('View', 'Lihat') }}
                      </button>
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>

            <div v-if="enrolledClasses.length > 4 && !classHistorySearch" class="text-right">
              <button
                type="button"
                @click="showAllClassHistory = !showAllClassHistory"
                class="text-xs font-bold text-[#0067AC] hover:underline cursor-pointer"
              >
                {{ showAllClassHistory ? l('Show Less', 'Tampilkan Ringkas') : l('View More >>', 'Selengkapnya >>') }}
              </button>
            </div>
          </div>
        </template>
      </div>

      <!-- ================================================================ -->
      <!-- TAB 2: TRANSACTION (Participants Pages Sheet Row 32-48)          -->
      <!-- ================================================================ -->
      <div v-else-if="activeTab === 'transactions'" class="space-y-4">
        <div class="bg-white rounded-3xl p-4 shadow-sm border border-gray-100 flex flex-col sm:flex-row items-start sm:items-center justify-between gap-3">
          <div>
            <h3 class="text-sm font-extrabold text-[#002855]">{{ l('Participant Transactions & Reimbursements', 'Transaksi & Klaim Biaya Peserta') }}</h3>
            <p class="text-[11px] text-gray-500">{{ l('Submit Meals, Internet, or Travel receipts per Class ID and monitor processing status.', 'Ajukan klaim Konsumsi, Internet, atau Perjalanan Dinas per Class ID dan pantau statusnya.') }}</p>
          </div>
          <button
            type="button"
            @click="openCreateTransactionModal()"
            class="px-4 py-2 rounded-full bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold shadow-xs transition flex items-center gap-1.5 cursor-pointer shrink-0"
          >
            <Plus class="w-3.5 h-3.5" />
            <span>{{ l('Create Transaction', 'Buat Transaksi') }}</span>
          </button>
        </div>

        <!-- Ongoing Transaction Cards -->
        <div class="bg-white rounded-3xl p-5 shadow-sm border border-gray-100 space-y-3">
          <h4 class="text-xs font-extrabold uppercase tracking-wider text-[#002855]">
            {{ l('Ongoing Transaction', 'Transaksi Sedang Diproses') }}
          </h4>
          <div v-if="ongoingTransactions.length === 0" class="py-5 text-center text-xs text-gray-400 bg-[#f8fafc] rounded-2xl">
            {{ l('No pending transactions right now.', 'Tidak ada pengajuan transaksi yang sedang diproses.') }}
          </div>
          <div v-else class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
            <button
              v-for="trx in ongoingTransactions"
              :key="trx.id"
              type="button"
              @click="viewTrxModal = trx"
              class="p-3.5 rounded-2xl bg-[#EBF4FC]/50 hover:bg-[#EBF4FC] border border-blue-100 text-left transition cursor-pointer space-y-1"
            >
              <p class="font-mono text-[10px] font-bold text-[#0067AC]">{{ trx.trx_number }} • {{ trx.class_code }}</p>
              <p class="font-bold text-xs text-gray-900 line-clamp-1">{{ trx.class_name }}</p>
              <p class="font-mono text-sm font-black text-[#002855]">{{ formatRupiah(trx.amount) }}</p>
              <p class="text-[10px] text-gray-500 truncate">{{ trx.remarks }}</p>
            </button>
          </div>
        </div>

        <!-- Transaction's History Table -->
        <div class="bg-white rounded-3xl p-5 shadow-sm border border-gray-100 space-y-3">
          <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
            <h4 class="text-sm font-extrabold text-[#002855]">{{ l("Transaction History", "Riwayat Transaksi") }}</h4>
            <div class="relative w-full sm:w-64">
              <Search class="w-3.5 h-3.5 text-gray-400 absolute left-3 top-2.5 pointer-events-none" />
              <input
                v-model="trxHistorySearch"
                type="text"
                :placeholder="l('Search class, remarks, or TRX...', 'Cari kelas, keterangan, atau TRX...')"
                class="w-full bg-[#f8fafc] border border-gray-200 rounded-xl pl-8 pr-3 py-2 text-xs focus:outline-none focus:border-[#0067AC]"
              />
            </div>
          </div>

          <div v-if="transactions.length === 0" class="py-8 text-center text-xs text-gray-400 bg-[#f8fafc] rounded-2xl">
            {{ l('No transaction claims submitted yet. Click Create Transaction to begin.', 'Belum ada transaksi yang diajukan. Klik Buat Transaksi untuk memulai.') }}
          </div>

          <div v-else class="overflow-x-auto border border-gray-100 rounded-2xl">
            <table class="w-full text-left text-xs">
              <thead class="bg-gray-50/80 text-gray-600 font-bold border-b border-gray-100">
                <tr>
                  <th class="py-2.5 px-3 whitespace-nowrap">{{ l('Class Name', 'Nama Kelas') }}</th>
                  <th class="py-2.5 px-3 text-right whitespace-nowrap">{{ l('Amount', 'Nominal') }}</th>
                  <th class="py-2.5 px-3 whitespace-nowrap">{{ l('Remarks', 'Keterangan') }}</th>
                  <th class="py-2.5 px-3 text-center whitespace-nowrap">{{ l('Status', 'Status') }}</th>
                  <th class="py-2.5 px-3 text-center whitespace-nowrap">{{ l('Action', 'Aksi') }}</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-gray-100">
                <tr v-for="trx in filteredTrxHistory" :key="trx.id" class="hover:bg-gray-50/50">
                  <td class="py-2.5 px-3">
                    <p class="font-bold text-gray-900">{{ trx.class_name }}</p>
                    <p class="font-mono text-[10px] text-[#0067AC]">{{ trx.trx_number }} • {{ trx.class_code }}</p>
                  </td>
                  <td class="py-2.5 px-3 text-right font-mono font-bold text-gray-900 whitespace-nowrap">{{ formatRupiah(trx.amount) }}</td>
                  <td class="py-2.5 px-3 text-gray-600">{{ trx.remarks }}</td>
                  <td class="py-2.5 px-3 text-center whitespace-nowrap">
                    <span class="px-2.5 py-0.5 rounded-full text-[10px] font-bold" :class="getTrxStatusDisplay(trx).tone">
                      {{ getTrxStatusDisplay(trx).text }}
                    </span>
                  </td>
                  <td class="py-2.5 px-3 text-center whitespace-nowrap">
                    <div class="inline-flex items-center gap-2 font-bold">
                      <button type="button" @click="viewTrxModal = trx" class="text-[#0067AC] hover:underline cursor-pointer">
                        {{ l('View', 'Lihat') }}
                      </button>
                      <template v-if="trx.status === 'PENDING_APPROVAL' || trx.status === 'REJECTED'">
                        <span class="text-gray-300">/</span>
                        <button type="button" @click="openEditTransactionModal(trx)" class="text-amber-600 hover:underline cursor-pointer">
                          {{ l('Edit', 'Ubah') }}
                        </button>
                        <span class="text-gray-300">/</span>
                        <button type="button" @click="handleDeleteTransaction(trx)" class="text-rose-600 hover:underline cursor-pointer">
                          {{ l('Delete', 'Hapus') }}
                        </button>
                      </template>
                    </div>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>

          <div v-if="transactions.length > 4 && !trxHistorySearch" class="text-right">
            <button
              type="button"
              @click="showAllTrxHistory = !showAllTrxHistory"
              class="text-xs font-bold text-[#0067AC] hover:underline cursor-pointer"
            >
              {{ showAllTrxHistory ? l('Show Less', 'Tampilkan Ringkas') : l('View More >>', 'Selengkapnya >>') }}
            </button>
          </div>
        </div>
      </div>

      <!-- TAB 3: TASKS -->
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

      <!-- TAB 4: CERTIFICATES -->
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

    <!-- ================================================================ -->
    <!-- POP-UP MODALS (Participants Pages + Existing Learner PWA)        -->
    <!-- ================================================================ -->

    <!-- Modal: Join Class via Class ID -->
    <div v-if="showJoinClassModal" class="fixed inset-0 z-50 overflow-y-auto flex items-center justify-center p-4">
      <div class="fixed inset-0 bg-slate-950/70 backdrop-blur-xs" @click="showJoinClassModal = false"></div>
      <form @submit.prevent="handleJoinClassSubmit" class="relative bg-white rounded-3xl max-w-md w-full p-6 shadow-2xl border border-gray-100 flex flex-col gap-4 z-10">
        <div class="flex items-center justify-between pb-3 border-b border-gray-100">
          <h3 class="font-bold text-sm text-[#002855]">{{ l('Join Class', 'Gabung Kelas') }}</h3>
          <button type="button" @click="showJoinClassModal = false" class="w-8 h-8 rounded-full bg-gray-100 flex items-center justify-center text-gray-500 cursor-pointer">
            <X class="w-4 h-4" />
          </button>
        </div>

        <div v-if="joinClassError" class="p-3 rounded-xl bg-rose-50 border border-rose-200 text-rose-700 text-xs">
          {{ joinClassError }}
        </div>

        <div class="space-y-3 text-xs">
          <div>
            <label class="block font-semibold text-gray-700 mb-1">{{ l('Class ID *', 'Kode Kelas (Class ID) *') }}</label>
            <input
              v-model="joinClassCode"
              type="text"
              required
              placeholder="CLS-2026-001 / C24_001"
              class="w-full rounded-xl border border-gray-200 px-3 py-2.5 text-xs font-mono font-bold text-[#002855] focus:border-[#0067AC] focus:outline-none"
            />
          </div>

          <div v-if="availableClasses.length > 0" class="space-y-1.5">
            <p class="text-[11px] font-bold text-gray-400 uppercase">{{ l('Available Class Batches:', 'Kelas yang Tersedia:') }}</p>
            <div class="max-h-40 overflow-y-auto space-y-1.5">
              <button
                v-for="ac in availableClasses"
                :key="ac.id"
                type="button"
                @click="joinClassCode = ac.class_code"
                class="w-full p-2.5 rounded-xl border text-left transition cursor-pointer flex items-center justify-between gap-2"
                :class="joinClassCode === ac.class_code ? 'bg-[#EBF4FC] border-[#0067AC]' : 'bg-[#f8fafc] border-gray-200 hover:border-[#0067AC]'"
              >
                <div>
                  <p class="font-bold text-gray-900 line-clamp-1">{{ ac.program_title }}</p>
                  <p class="text-[10px] text-gray-500">{{ ac.batch_name }} • {{ ac.location }}</p>
                </div>
                <span class="font-mono text-[10px] font-bold text-[#0067AC] shrink-0">{{ ac.class_code }}</span>
              </button>
            </div>
          </div>
        </div>

        <div class="flex items-center justify-end gap-2 pt-2 border-t border-gray-100">
          <button type="button" @click="showJoinClassModal = false" class="px-4 py-2 rounded-full bg-gray-100 text-xs font-semibold text-gray-600 cursor-pointer">
            {{ l('Cancel', 'Batal') }}
          </button>
          <button
            type="submit"
            :disabled="joinClassMutation.isPending.value"
            class="px-5 py-2 rounded-full bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold disabled:opacity-50 cursor-pointer"
          >
            {{ joinClassMutation.isPending.value ? l('Joining...', 'Memproses...') : l('Join', 'Gabung') }}
          </button>
        </div>
      </form>
    </div>

    <!-- Modal: Class Info (Participants Pages Column L-O Row 17-23) -->
    <div v-if="classInfoModal" class="fixed inset-0 z-50 overflow-y-auto flex items-center justify-center p-4">
      <div class="fixed inset-0 bg-slate-950/70 backdrop-blur-xs" @click="classInfoModal = null"></div>
      <div class="relative bg-white rounded-3xl max-w-lg w-full p-6 shadow-2xl border border-gray-100 flex flex-col gap-4 z-10">
        <div class="flex items-center justify-between pb-3 border-b border-gray-100">
          <div>
            <h3 class="font-bold text-sm text-[#002855]">{{ l('Class Info', 'Informasi Kelas') }}</h3>
            <p class="font-mono text-[11px] font-bold text-[#0067AC]">{{ classInfoModal.class_code }} • {{ classInfoModal.batch_name }}</p>
          </div>
          <button type="button" @click="classInfoModal = null" class="w-8 h-8 rounded-full bg-gray-100 flex items-center justify-center text-gray-500 cursor-pointer">
            <X class="w-4 h-4" />
          </button>
        </div>

        <div class="bg-[#f8fafc] rounded-2xl p-4 border border-gray-200 space-y-2.5 text-xs">
          <div class="grid grid-cols-3 gap-2">
            <span class="font-semibold text-gray-500">{{ l('Class Name', 'Nama Kelas') }}</span>
            <span class="col-span-2 font-bold text-gray-900">{{ classInfoModal.program_title }}</span>
          </div>
          <div class="grid grid-cols-3 gap-2">
            <span class="font-semibold text-gray-500">{{ l('Date', 'Tanggal') }}</span>
            <span class="col-span-2 text-gray-800">{{ classInfoModal.start_date }} - {{ classInfoModal.end_date }}</span>
          </div>
          <div class="grid grid-cols-3 gap-2">
            <span class="font-semibold text-gray-500">{{ l('Location', 'Lokasi') }}</span>
            <span class="col-span-2 text-gray-800">{{ classInfoModal.location }}</span>
          </div>
          <div class="grid grid-cols-3 gap-2">
            <span class="font-semibold text-gray-500">{{ l('Status', 'Status') }}</span>
            <span class="col-span-2">
              <span class="px-2 py-0.5 rounded-full text-[10px] font-bold" :class="getClassHistoryStatusLabel(classInfoModal).tone">
                {{ getClassHistoryStatusLabel(classInfoModal).text }} ({{ classInfoModal.attendance_percentage }}%)
              </span>
            </span>
          </div>
          <div class="grid grid-cols-3 gap-2">
            <span class="font-semibold text-gray-500">PIC</span>
            <span class="col-span-2 font-semibold text-gray-800">{{ classInfoModal.pic_name || 'HC Training PIC' }}</span>
          </div>
          <div class="grid grid-cols-3 gap-2">
            <span class="font-semibold text-gray-500">{{ l('Note', 'Catatan') }}</span>
            <span class="col-span-2 text-gray-700">{{ classInfoModal.notes || classInfoModal.description || '-' }}</span>
          </div>
        </div>

        <div class="flex items-center justify-between pt-2 border-t border-gray-100">
          <button
            type="button"
            @click="openCreateTransactionModal(classInfoModal.class_code)"
            class="px-4 py-2 rounded-full bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold transition flex items-center gap-1.5 cursor-pointer"
          >
            <Plus class="w-3.5 h-3.5" />
            <span>{{ l('Create Transaction', 'Buat Transaksi') }}</span>
          </button>
          <button type="button" @click="classInfoModal = null" class="px-4 py-2 rounded-full bg-gray-100 text-xs font-semibold text-gray-600 cursor-pointer">
            {{ l('Close', 'Tutup') }}
          </button>
        </div>
      </div>
    </div>

    <!-- Modal: Create / Edit Transaction (Participants Pages Column L-O Row 33-41) -->
    <div v-if="showTrxFormModal" class="fixed inset-0 z-50 overflow-y-auto flex items-center justify-center p-4">
      <div class="fixed inset-0 bg-slate-950/70 backdrop-blur-xs" @click="showTrxFormModal = false"></div>
      <form @submit.prevent="handleSaveTransactionForm" class="relative bg-white rounded-3xl max-w-2xl w-full p-6 shadow-2xl border border-gray-100 flex flex-col gap-4 z-10 max-h-[90vh] overflow-y-auto">
        <div class="flex items-center justify-between pb-3 border-b border-gray-100">
          <h3 class="font-bold text-sm text-[#002855]">
            {{ editingTransaction ? l('Edit Transaction', 'Ubah Transaksi') : l('Create Transaction', 'Buat Transaksi') }}
          </h3>
          <button type="button" @click="showTrxFormModal = false" class="w-8 h-8 rounded-full bg-gray-100 flex items-center justify-center text-gray-500 cursor-pointer">
            <X class="w-4 h-4" />
          </button>
        </div>

        <div v-if="trxFormError" class="p-3 rounded-xl bg-rose-50 border border-rose-200 text-rose-700 text-xs">
          {{ trxFormError }}
        </div>

        <div class="space-y-3 text-xs">
          <div>
            <label class="block font-semibold text-gray-700 mb-1">{{ l('Class ID *', 'Kode Kelas (Class ID) *') }}</label>
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
              <input
                v-model="trxFormClassCode"
                type="text"
                required
                placeholder="CLS-2026-001"
                class="w-full rounded-xl border border-gray-200 px-3 py-2 text-xs font-mono font-bold text-[#002855] focus:border-[#0067AC] focus:outline-none"
              />
              <select
                v-if="enrolledClasses.length > 0"
                :value="trxFormClassCode"
                @change="(e) => { trxFormClassCode = (e.target as HTMLSelectElement).value }"
                class="w-full rounded-xl border border-gray-200 px-3 py-2 text-xs bg-[#f8fafc] focus:border-[#0067AC] focus:outline-none"
              >
                <option value="">{{ l('-- Pick Enrolled Class --', '-- Pilih Kelas Terdaftar --') }}</option>
                <option v-for="cls in enrolledClasses" :key="cls.id" :value="cls.class_code">
                  {{ cls.class_code }} — {{ cls.program_title }}
                </option>
              </select>
            </div>
          </div>

          <!-- Items Table: File | Remarks | Amount -->
          <div class="overflow-x-auto border border-gray-200 rounded-2xl">
            <table class="w-full text-left text-xs">
              <thead class="bg-[#f8fafc] text-gray-600 font-bold border-b border-gray-200">
                <tr>
                  <th class="py-2 px-3 whitespace-nowrap">{{ l('File (Receipt)', 'Berkas Bukti') }}</th>
                  <th class="py-2 px-3 whitespace-nowrap">{{ l('Remarks', 'Keterangan') }}</th>
                  <th class="py-2 px-3 text-right whitespace-nowrap">{{ l('Amount (Rp)', 'Nominal (Rp)') }}</th>
                  <th class="py-2 px-2 w-10 text-center"></th>
                </tr>
              </thead>
              <tbody class="divide-y divide-gray-100">
                <tr v-for="(item, idx) in trxFormItems" :key="idx">
                  <td class="py-2 px-3">
                    <input
                      type="file"
                      accept=".pdf,.jpg,.jpeg,.png,.doc,.docx"
                      @change="onTrxItemFileChange($event, idx)"
                      class="w-full text-[11px] text-gray-600 file:mr-2 file:py-1 file:px-2.5 file:rounded-lg file:border-0 file:bg-[#EBF4FC] file:text-[#0067AC] file:font-semibold"
                    />
                    <p v-if="!item.file && item.existing_file_name" class="text-[10px] text-emerald-700 mt-0.5 truncate">
                      {{ l('Saved:', 'Tersimpan:') }} {{ item.existing_file_name }}
                    </p>
                  </td>
                  <td class="py-2 px-3">
                    <select
                      v-model="item.remarks"
                      class="w-full bg-white border border-gray-200 rounded-lg px-2 py-1.5 text-xs focus:border-[#0067AC] focus:outline-none"
                    >
                      <option value="Meals">Meals</option>
                      <option value="Internet">Internet</option>
                      <option value="Transportation">Transportation</option>
                      <option value="Accommodation">Accommodation</option>
                      <option value="Business Trip Allowance">Business Trip Allowance</option>
                      <option value="Material">Material</option>
                      <option value="Miscellaneous">Miscellaneous</option>
                    </select>
                  </td>
                  <td class="py-2 px-3">
                    <input
                      v-model="item.amount"
                      type="number"
                      min="1000"
                      step="1000"
                      required
                      class="w-full bg-white border border-gray-200 rounded-lg px-2.5 py-1.5 text-right font-mono font-bold focus:border-[#0067AC] focus:outline-none"
                    />
                  </td>
                  <td class="py-2 px-2 text-center">
                    <button
                      v-if="trxFormItems.length > 1"
                      type="button"
                      @click="removeTransactionItemRow(idx)"
                      class="p-1 text-rose-500 hover:bg-rose-50 rounded-lg cursor-pointer"
                    >
                      <Trash2 class="w-3.5 h-3.5" />
                    </button>
                  </td>
                </tr>
              </tbody>
              <tfoot class="bg-[#f8fafc] border-t border-gray-200 font-bold">
                <tr>
                  <td colspan="2" class="py-2.5 px-3 text-right text-gray-600">{{ l('Total', 'Total') }}</td>
                  <td class="py-2.5 px-3 text-right font-mono text-[#002855]">{{ formatRupiah(trxDraftTotal) }}</td>
                  <td></td>
                </tr>
              </tfoot>
            </table>
          </div>

          <div>
            <button
              type="button"
              @click="addTransactionItemRow"
              class="px-3.5 py-1.5 rounded-full bg-emerald-50 hover:bg-emerald-100 text-emerald-700 border border-emerald-200 text-xs font-bold inline-flex items-center gap-1.5 cursor-pointer"
            >
              <Plus class="w-3.5 h-3.5" />
              <span>{{ l('Add File', 'Tambah Item') }}</span>
            </button>
          </div>
        </div>

        <div class="flex items-center justify-end gap-2 pt-2 border-t border-gray-100">
          <button type="button" @click="showTrxFormModal = false" class="px-4 py-2 rounded-full bg-gray-100 text-xs font-semibold text-gray-600 cursor-pointer">
            {{ l('Cancel', 'Batal') }}
          </button>
          <button
            type="submit"
            :disabled="createTransactionMutation.isPending.value || updateTransactionMutation.isPending.value"
            class="px-5 py-2 rounded-full bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold disabled:opacity-50 cursor-pointer"
          >
            {{ createTransactionMutation.isPending.value || updateTransactionMutation.isPending.value
              ? l('Submitting...', 'Menyimpan...')
              : editingTransaction
              ? l('Save Changes', 'Simpan Perubahan')
              : l('Submit', 'Kirim') }}
          </button>
        </div>
      </form>
    </div>

    <!-- Modal: Your Transaction Detail (Participants Pages Column L-O Row 43-49) -->
    <div v-if="viewTrxModal" class="fixed inset-0 z-50 overflow-y-auto flex items-center justify-center p-4">
      <div class="fixed inset-0 bg-slate-950/70 backdrop-blur-xs" @click="viewTrxModal = null"></div>
      <div class="relative bg-white rounded-3xl max-w-xl w-full p-6 shadow-2xl border border-gray-100 flex flex-col gap-4 z-10">
        <div class="flex items-center justify-between pb-3 border-b border-gray-100">
          <div>
            <h3 class="font-bold text-sm text-[#002855]">{{ l('Your Transaction', 'Rincian Transaksi Anda') }}</h3>
            <p class="font-mono text-[11px] font-bold text-[#0067AC]">{{ viewTrxModal.trx_number }} • {{ viewTrxModal.class_code }}</p>
          </div>
          <span class="px-2.5 py-0.5 rounded-full text-[10px] font-bold" :class="getTrxStatusDisplay(viewTrxModal).tone">
            {{ getTrxStatusDisplay(viewTrxModal).text }}
          </span>
        </div>

        <div class="overflow-x-auto border border-gray-200 rounded-2xl">
          <table class="w-full text-left text-xs">
            <thead class="bg-[#f8fafc] text-gray-600 font-bold border-b border-gray-200">
              <tr>
                <th class="py-2 px-3">{{ l('File', 'Berkas') }}</th>
                <th class="py-2 px-3">{{ l('Remarks', 'Keterangan') }}</th>
                <th class="py-2 px-3 text-right">{{ l('Amount', 'Nominal') }}</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
              <tr v-for="(item, idx) in viewTrxModal.items" :key="idx">
                <td class="py-2 px-3">
                  <a v-if="item.file_url" :href="item.file_url" target="_blank" rel="noopener noreferrer" class="text-[#0067AC] font-semibold hover:underline">
                    {{ item.file_name || `File ${idx + 1}` }}
                  </a>
                  <span v-else class="text-gray-400">-</span>
                </td>
                <td class="py-2 px-3 font-medium text-gray-800">{{ item.remarks }}</td>
                <td class="py-2 px-3 text-right font-mono font-bold">{{ formatRupiah(item.amount) }}</td>
              </tr>
            </tbody>
            <tfoot class="bg-[#f8fafc] border-t border-gray-200 font-bold">
              <tr>
                <td colspan="2" class="py-2 px-3 text-right">{{ l('Total', 'Total') }}</td>
                <td class="py-2 px-3 text-right font-mono text-[#002855]">{{ formatRupiah(viewTrxModal.amount) }}</td>
              </tr>
            </tfoot>
          </table>
        </div>

        <div v-if="viewTrxModal.checker_notes" class="p-3 rounded-xl bg-amber-50 border border-amber-200 text-xs text-amber-900">
          <strong>{{ l('Checker Note:', 'Catatan Pemeriksa:') }}</strong> {{ viewTrxModal.checker_notes }}
        </div>

        <div class="flex items-center justify-between pt-2 border-t border-gray-100">
          <div class="flex items-center gap-2">
            <button
              v-if="viewTrxModal.status === 'PENDING_APPROVAL' || viewTrxModal.status === 'REJECTED'"
              type="button"
              @click="handleDeleteTransaction(viewTrxModal)"
              class="px-3.5 py-2 rounded-full bg-rose-600 hover:bg-rose-700 text-white text-xs font-bold inline-flex items-center gap-1 cursor-pointer"
            >
              <Trash2 class="w-3.5 h-3.5" />
              <span>{{ l('Delete', 'Hapus') }}</span>
            </button>
            <button
              v-if="viewTrxModal.status === 'PENDING_APPROVAL' || viewTrxModal.status === 'REJECTED'"
              type="button"
              @click="openEditTransactionModal(viewTrxModal)"
              class="px-3.5 py-2 rounded-full bg-[#0067AC] hover:bg-[#00528c] text-white text-xs font-bold inline-flex items-center gap-1 cursor-pointer"
            >
              <Edit2 class="w-3.5 h-3.5" />
              <span>{{ l('Edit', 'Ubah') }}</span>
            </button>
          </div>
          <button type="button" @click="viewTrxModal = null" class="px-4 py-2 rounded-full bg-gray-100 text-xs font-semibold text-gray-600 cursor-pointer">
            {{ l('Close', 'Tutup') }}
          </button>
        </div>
      </div>
    </div>

    <!-- Modal: Documentation Photo Preview -->
    <div v-if="previewPhoto" class="fixed inset-0 z-50 flex items-center justify-center p-4">
      <div class="fixed inset-0 bg-slate-950/80 backdrop-blur-xs" @click="previewPhoto = null"></div>
      <div class="relative bg-white rounded-3xl max-w-2xl w-full p-4 shadow-2xl z-10 space-y-3">
        <div class="flex items-center justify-between">
          <div>
            <p class="font-bold text-sm text-[#002855]">{{ previewPhoto.class_name || l('Class Documentation', 'Dokumentasi Kelas') }}</p>
            <p class="text-[11px] text-gray-400 font-mono">{{ previewPhoto.class_code }}</p>
          </div>
          <button type="button" @click="previewPhoto = null" class="w-8 h-8 rounded-full bg-gray-100 flex items-center justify-center text-gray-500 cursor-pointer">
            <X class="w-4 h-4" />
          </button>
        </div>
        <img :src="previewPhoto.url" :alt="previewPhoto.title" class="w-full max-h-[70vh] object-contain rounded-2xl bg-gray-100" />
      </div>
    </div>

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
    <nav class="md:hidden fixed bottom-0 left-0 right-0 bg-white border-t border-gray-200 px-3 py-2 flex items-center justify-around z-40 shadow-lg">
      <button
        type="button"
        @click="activeTab = 'dashboard'"
        class="flex flex-col items-center text-[10px] font-semibold gap-1 cursor-pointer"
        :class="activeTab === 'dashboard' ? 'text-[#0067AC]' : 'text-gray-400'"
      >
        <LayoutDashboard class="w-4 h-4" />
        <span>{{ l('Home', 'Beranda') }}</span>
      </button>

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
        @click="activeTab = 'transactions'"
        class="flex flex-col items-center text-[10px] font-semibold gap-1 cursor-pointer"
        :class="activeTab === 'transactions' ? 'text-[#0067AC]' : 'text-gray-400'"
      >
        <Receipt class="w-4 h-4" />
        <span>{{ l('Claims', 'Klaim') }}</span>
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
        <span>{{ l('Certs', 'Sertifikat') }}</span>
      </button>
    </nav>
  </div>
</template>
