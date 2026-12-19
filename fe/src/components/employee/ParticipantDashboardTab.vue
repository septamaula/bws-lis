<script setup>
import { computed, ref, watch } from 'vue';
import {
  ChevronLeft,
  ChevronRight,
  Image as ImageIcon,
  Images,
  CalendarDays,
  CalendarClock,
  CheckCircle2,
  ReceiptText,
  Wallet,
  MapPin,
  ArrowRight,
  Maximize2,
} from 'lucide-vue-next';
import { useI18n } from '@/i18n';
import { fetchPortalPhotoBlobUrl } from '@/composables/useLearnerData';

const props = defineProps({
  userName: {
    type: String,
    default: '',
  },
  attendedCount: {
    type: Number,
    default: 0,
  },
  eligibleCount: {
    type: Number,
    default: 0,
  },
  excusedCount: {
    type: Number,
    default: 0,
  },
  attendancePct: {
    type: Number,
    default: 0,
  },
  documentationPhotos: {
    type: Array,
    default: () => [],
  },
  upcomingClasses: {
    type: Array,
    default: () => [],
  },
  ongoingTransactions: {
    type: Array,
    default: () => [],
  },
});

const emit = defineEmits(['navigate', 'select-class', 'select-transaction', 'preview-photo']);

const { l, locale } = useI18n();

const photoOffset = ref(0);
const resolvedUrls = ref({});
const loadingUrls = ref({});
const failedUrls = ref({});

const maxPhotoOffset = computed(() => Math.max(0, props.documentationPhotos.length - 2));

const visiblePhotos = computed(() =>
  props.documentationPhotos
    .slice(photoOffset.value, photoOffset.value + 2)
    .map((photo, localIdx) => ({
      ...photo,
      globalIndex: photoOffset.value + localIdx,
    }))
);

const visibleUpcoming = computed(() => props.upcomingClasses.slice(0, 4));
const visibleOngoing = computed(() => props.ongoingTransactions.slice(0, 4));

const displayName = computed(() =>
  props.userName || l('Bank Woori Saudara Employee', 'Pegawai Bank Woori Saudara')
);

// Split "Name (Role)" so the role can be shown as a subtle subtitle instead of a long headline.
const nameParts = computed(() => {
  const raw = displayName.value.trim();
  const match = raw.match(/^(.*?)\s*\((.+)\)\s*$/);
  if (match) {
    return { name: match[1].trim(), role: match[2].trim() };
  }
  return { name: raw, role: '' };
});

const userInitials = computed(() => {
  const parts = nameParts.value.name.split(/\s+/).filter(Boolean);
  if (parts.length === 0) return 'U';
  if (parts.length === 1) return parts[0].slice(0, 2).toUpperCase();
  return `${parts[0][0]}${parts[parts.length - 1][0]}`.toUpperCase();
});

const formattedToday = computed(() =>
  new Intl.DateTimeFormat(locale.value === 'id' ? 'id-ID' : 'en-US', {
    weekday: 'long',
    day: 'numeric',
    month: 'long',
    year: 'numeric',
  }).format(new Date())
);

const clampedAttendancePct = computed(() =>
  Math.min(100, Math.max(0, Number(props.attendancePct) || 0))
);

// SVG Donut Ring metrics (r = 36, C = 2 * pi * 36)
const ringCircumference = 2 * Math.PI * 36;
const ringDashOffset = computed(
  () => ringCircumference * (1 - clampedAttendancePct.value / 100)
);

const attendanceTheme = computed(() => {
  if (props.eligibleCount === 0) {
    return {
      stroke: '#CBD5E1',
      text: 'text-slate-500',
      badgeBg: 'bg-slate-100 text-slate-600 border-slate-200',
      badgeLabel: l('No Classes Yet', 'Belum Ada Kelas'),
    };
  }
  if (clampedAttendancePct.value >= 80) {
    return {
      stroke: '#059669',
      text: 'text-emerald-700',
      badgeBg: 'bg-emerald-50 text-emerald-700 border-emerald-200',
      badgeLabel: l('On Track', 'Sesuai Target'),
    };
  }
  if (clampedAttendancePct.value > 0) {
    return {
      stroke: '#D97706',
      text: 'text-amber-700',
      badgeBg: 'bg-amber-50 text-amber-700 border-amber-200',
      badgeLabel: l('In Progress', 'Perlu Ditingkatkan'),
    };
  }
  return {
    stroke: '#0067AC',
    text: 'text-[#002855]',
    badgeBg: 'bg-[#EBF4FC] text-[#0067AC] border-[#C9E1F7]',
    badgeLabel: l('Not Recorded', 'Belum Tercatat'),
  };
});

const dateFormatter = computed(
  () =>
    new Intl.DateTimeFormat(locale.value === 'id' ? 'id-ID' : 'en-US', {
      day: 'numeric',
      month: 'short',
      year: 'numeric',
    })
);

function getPhotoKey(photo) {
  return photo.stream_url || photo.url || `${photo.class_id}-${photo.photo_index}`;
}

async function resolvePhoto(photo) {
  const key = getPhotoKey(photo);
  if (!key || resolvedUrls.value[key] || loadingUrls.value[key] || failedUrls.value[key]) {
    return;
  }

  if (!photo.stream_url) {
    resolvedUrls.value = { ...resolvedUrls.value, [key]: photo.url || '' };
    return;
  }

  loadingUrls.value = { ...loadingUrls.value, [key]: true };
  try {
    const blobUrl = await fetchPortalPhotoBlobUrl(photo.stream_url);
    resolvedUrls.value = { ...resolvedUrls.value, [key]: blobUrl };
  } catch {
    failedUrls.value = { ...failedUrls.value, [key]: true };
  } finally {
    const next = { ...loadingUrls.value };
    delete next[key];
    loadingUrls.value = next;
  }
}

watch(
  () => props.documentationPhotos,
  (list) => {
    if (photoOffset.value > Math.max(0, list.length - 2)) {
      photoOffset.value = 0;
    }
    visiblePhotos.value.forEach((photo) => {
      resolvePhoto(photo);
    });
  },
  { immediate: true, deep: true }
);

watch(photoOffset, () => {
  visiblePhotos.value.forEach((photo) => {
    resolvePhoto(photo);
  });
});

function prevPhotos() {
  photoOffset.value = Math.max(0, photoOffset.value - 2);
}

function nextPhotos() {
  photoOffset.value = Math.min(maxPhotoOffset.value, photoOffset.value + 2);
}

function formatDateRange(startDate, endDate) {
  if (!startDate && !endDate) {
    return l('Date TBD', 'Tanggal belum ditentukan');
  }
  const parseIso = (raw) => {
    const [y, m, d] = String(raw).slice(0, 10).split('-').map(Number);
    if (!y || !m || !d) return null;
    return new Date(y, m - 1, d);
  };
  const s = startDate ? parseIso(startDate) : null;
  const e = endDate ? parseIso(endDate) : null;
  if (s && e && startDate !== endDate) {
    return `${dateFormatter.value.format(s)} – ${dateFormatter.value.format(e)}`;
  }
  const target = s || e;
  return target ? dateFormatter.value.format(target) : l('Date TBD', 'Tanggal belum ditentukan');
}

function formatRupiah(amount) {
  return new Intl.NumberFormat(locale.value === 'id' ? 'id-ID' : 'en-US', {
    style: 'currency',
    currency: 'IDR',
    maximumFractionDigits: 0,
  }).format(amount || 0);
}

function getTileClasses(idx) {
  if (idx === 0) {
    return 'bg-gradient-to-br from-[#0067AC] to-[#004A84] hover:from-[#005B9A] hover:to-[#003876] text-white border-[#00528c] shadow-sm';
  }
  return 'bg-[#F0F7FD] hover:bg-[#E1EFFB] text-[#002855] border-[#C9E1F7]';
}

function getTileSubtextClasses(idx) {
  return idx === 0 ? 'text-sky-100' : 'text-[#004A84]';
}

function getTileIconClasses(idx) {
  return idx === 0 ? 'text-sky-200' : 'text-[#0067AC]';
}
</script>

<template>
  <div class="flex flex-col gap-5">
    <!-- Refined Welcome Banner -->
    <section class="relative overflow-hidden bg-white rounded-2xl border border-slate-200/80 shadow-[0_2px_14px_-6px_rgba(0,40,85,0.1)] px-5 py-4 flex flex-col sm:flex-row sm:items-center justify-between gap-4">
      <!-- BWS Signature Wave Accent -->
      <svg
        class="pointer-events-none select-none absolute right-0 top-0 bottom-0 h-full w-64 sm:w-80 opacity-[0.14]"
        viewBox="0 0 320 100"
        fill="none"
        preserveAspectRatio="none"
        aria-hidden="true"
      >
        <path d="M50 100 C130 95 190 15 320 0 L320 100 Z" fill="#00A0E9" />
        <path d="M125 100 C190 95 235 28 320 12 L320 100 Z" fill="#0067AC" />
      </svg>

      <div class="relative z-10 flex items-center gap-3.5 min-w-0">
        <div class="w-12 h-12 rounded-2xl bg-gradient-to-br from-[#0067AC] to-[#003876] text-white font-extrabold text-sm flex items-center justify-center shadow-sm ring-4 ring-[#EBF4FC] shrink-0">
          {{ userInitials }}
        </div>
        <div class="min-w-0">
          <p class="text-[11px] font-bold uppercase tracking-[0.16em] text-[#0067AC] leading-none">
            {{ l('HI,', 'HALO,') }}
          </p>
          <h1 class="text-lg sm:text-xl font-extrabold text-[#002855] tracking-tight leading-tight mt-1 truncate">
            {{ nameParts.name }}
          </h1>
          <p v-if="nameParts.role" class="text-xs font-medium text-slate-500 mt-0.5 truncate">
            {{ nameParts.role }}
          </p>
        </div>
      </div>

      <div class="relative z-10 flex items-center gap-2 self-start sm:self-center">
        <span class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full bg-white/90 backdrop-blur-xs border border-slate-200/90 text-[11px] font-semibold text-slate-600 shadow-2xs whitespace-nowrap">
          <CalendarDays class="w-3.5 h-3.5 text-[#0067AC]" />
          <span>{{ formattedToday }}</span>
        </span>
      </div>
    </section>

    <!-- Row 1: Your Attendance Status & Documentation -->
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-5 items-stretch">
      <!-- Your Attendance Status -->
      <section class="flex flex-col bg-white rounded-2xl border border-slate-200/80 shadow-[0_2px_14px_-6px_rgba(0,40,85,0.09)] hover:shadow-[0_8px_24px_-8px_rgba(0,103,172,0.14)] transition-shadow overflow-hidden">
        <div class="px-5 py-3.5 border-b border-slate-100 flex items-center justify-between gap-3">
          <div class="flex items-center gap-2.5 min-w-0">
            <span class="w-8 h-8 rounded-xl bg-[#EBF4FC] text-[#0067AC] flex items-center justify-center shrink-0">
              <CheckCircle2 class="w-4 h-4" />
            </span>
            <h2 class="text-sm font-extrabold text-[#002855] tracking-tight truncate">
              {{ l('Your Attendance Status', 'Status Kehadiran Anda') }}
            </h2>
          </div>

          <span
            class="px-2.5 py-0.5 rounded-full text-[10px] font-bold border shrink-0"
            :class="attendanceTheme.badgeBg"
          >
            {{ attendanceTheme.badgeLabel }}
          </span>
        </div>

        <div class="flex-1 px-5 py-5 flex flex-col justify-center bg-gradient-to-b from-white to-slate-50/60">
          <div class="flex items-center justify-center gap-6 sm:gap-10">
            <!-- Circular Progress Gauge -->
            <div class="relative w-24 h-24 shrink-0 flex items-center justify-center">
              <svg class="w-24 h-24 -rotate-90" viewBox="0 0 88 88" aria-hidden="true">
                <circle
                  cx="44"
                  cy="44"
                  r="36"
                  fill="none"
                  stroke="#E2E8F0"
                  stroke-width="8"
                />
                <circle
                  cx="44"
                  cy="44"
                  r="36"
                  fill="none"
                  :stroke="attendanceTheme.stroke"
                  stroke-width="8"
                  stroke-linecap="round"
                  :stroke-dasharray="ringCircumference"
                  :stroke-dashoffset="ringDashOffset"
                  class="transition-all duration-700 ease-out"
                />
              </svg>
              <div class="absolute inset-0 flex flex-col items-center justify-center">
                <span class="text-xl font-extrabold font-mono text-[#002855] leading-none tabular-nums">
                  {{ attendancePct }}%
                </span>
                <span class="text-[9px] font-bold uppercase tracking-wider text-slate-400 mt-1">
                  {{ l('Rate', 'Hadir') }}
                </span>
              </div>
            </div>

            <!-- Classes Counter -->
            <div class="h-14 w-px bg-slate-200 hidden sm:block"></div>

            <div class="text-left">
              <p class="text-[11px] font-bold uppercase tracking-wider text-slate-400">
                {{ l('Classes Attended', 'Kelas Dihadiri') }}
              </p>
              <p class="text-2xl sm:text-3xl font-extrabold text-[#002855] leading-tight tabular-nums mt-1">
                {{ attendedCount }}
                <span class="text-base font-semibold text-slate-400">{{ l('of', 'dari') }}</span>
                {{ eligibleCount }}
              </p>
              <p class="text-xs font-medium text-slate-500 mt-0.5">
                {{ l('Classes', 'Kelas') }}
              </p>
            </div>
          </div>

          <p
            v-if="excusedCount > 0"
            class="text-[11px] font-medium text-slate-500 text-center mt-4 pt-3 border-t border-slate-100"
          >
            {{
              excusedCount === 1
                ? l('{count} excused absence excluded', '{count} izin resmi dikecualikan', { count: excusedCount })
                : l('{count} excused absences excluded', '{count} izin resmi dikecualikan', { count: excusedCount })
            }}
          </p>
        </div>
      </section>

      <!-- Documentation -->
      <section class="flex flex-col bg-white rounded-2xl border border-slate-200/80 shadow-[0_2px_14px_-6px_rgba(0,40,85,0.09)] hover:shadow-[0_8px_24px_-8px_rgba(0,103,172,0.14)] transition-shadow overflow-hidden">
        <div class="px-5 py-3.5 border-b border-slate-100 flex items-center justify-between gap-3">
          <div class="flex items-center gap-2.5 min-w-0">
            <span class="w-8 h-8 rounded-xl bg-[#EBF4FC] text-[#0067AC] flex items-center justify-center shrink-0">
              <Images class="w-4 h-4" />
            </span>
            <h2 class="text-sm font-extrabold text-[#002855] tracking-tight truncate">
              {{ l('Documentation', 'Dokumentasi') }}
            </h2>
          </div>

          <div
            v-if="documentationPhotos.length > 2"
            class="flex items-center gap-1.5 shrink-0"
          >
            <span class="text-[11px] font-mono font-semibold text-slate-500 mr-0.5">
              {{ photoOffset + 1 }}–{{ Math.min(photoOffset + 2, documentationPhotos.length) }}/{{ documentationPhotos.length }}
            </span>
            <button
              type="button"
              @click="prevPhotos"
              :disabled="photoOffset === 0"
              class="w-7 h-7 rounded-full bg-slate-100 hover:bg-[#EBF4FC] hover:text-[#0067AC] text-[#002855] disabled:opacity-40 flex items-center justify-center transition cursor-pointer disabled:cursor-not-allowed"
              :aria-label="l('Previous photos', 'Foto sebelumnya')"
            >
              <ChevronLeft class="w-3.5 h-3.5" />
            </button>
            <button
              type="button"
              @click="nextPhotos"
              :disabled="photoOffset >= maxPhotoOffset"
              class="w-7 h-7 rounded-full bg-slate-100 hover:bg-[#EBF4FC] hover:text-[#0067AC] text-[#002855] disabled:opacity-40 flex items-center justify-center transition cursor-pointer disabled:cursor-not-allowed"
              :aria-label="l('Next photos', 'Foto berikutnya')"
            >
              <ChevronRight class="w-3.5 h-3.5" />
            </button>
          </div>
          <span
            v-else
            class="px-2.5 py-0.5 rounded-full text-[10px] font-bold bg-slate-100 text-slate-500 shrink-0"
          >
            {{ documentationPhotos.length }} {{ l('Photos', 'Foto') }}
          </span>
        </div>

        <div class="flex-1 p-4 flex flex-col justify-center bg-gradient-to-b from-white to-slate-50/60">
          <div
            v-if="documentationPhotos.length === 0"
            class="flex-1 min-h-32 rounded-xl bg-slate-50/90 border border-dashed border-slate-200 flex flex-col items-center justify-center gap-2 px-4 py-6 text-center"
          >
            <div class="w-10 h-10 rounded-2xl bg-[#EBF4FC] text-[#0067AC] flex items-center justify-center">
              <ImageIcon class="w-5 h-5" />
            </div>
            <div>
              <p class="text-xs font-bold text-slate-700">
                {{ l('No documentation photos yet', 'Belum ada foto dokumentasi') }}
              </p>
              <p class="text-[11px] text-slate-400 mt-0.5">
                {{ l('Class activity photos for this period will appear here.', 'Foto kegiatan kelas untuk periode ini akan tampil di sini.') }}
              </p>
            </div>
          </div>

          <div v-else class="grid grid-cols-2 gap-3">
            <button
              v-for="(photo, localIdx) in visiblePhotos"
              :key="getPhotoKey(photo)"
              type="button"
              @click="emit('preview-photo', photo.globalIndex)"
              class="group relative aspect-[16/10] w-full rounded-xl overflow-hidden border transition-all duration-200 cursor-pointer focus:outline-none focus-visible:ring-2 focus-visible:ring-[#0067AC]"
              :class="localIdx === 0 ? 'bg-[#0067AC] border-[#005792]' : 'bg-[#D0E6F9] border-[#A8D1F5]'"
              :aria-label="`${l('Photo', 'Foto')} ${photo.globalIndex + 1}: ${photo.class_name || photo.title}`"
            >
              <div
                v-if="loadingUrls[getPhotoKey(photo)]"
                class="w-full h-full animate-pulse bg-slate-200/70"
              ></div>

              <img
                v-else-if="resolvedUrls[getPhotoKey(photo)] && !failedUrls[getPhotoKey(photo)]"
                :src="resolvedUrls[getPhotoKey(photo)]"
                :alt="photo.class_name || photo.title || l('Photo', 'Foto')"
                class="w-full h-full object-cover group-hover:scale-105 transition duration-300"
                @error="failedUrls = { ...failedUrls, [getPhotoKey(photo)]: true }"
              />

              <div
                v-else
                class="w-full h-full flex flex-col items-center justify-center gap-1 px-2"
                :class="localIdx === 0 ? 'text-white' : 'text-[#002855]'"
              >
                <ImageIcon class="w-5 h-5 opacity-75" />
                <span class="text-xs font-bold">{{ l('Photo', 'Foto') }} {{ photo.globalIndex + 1 }}</span>
                <span v-if="failedUrls[getPhotoKey(photo)]" class="text-[10px] opacity-80">
                  {{ l('Unable to load image', 'Gambar tidak dapat dimuat') }}
                </span>
              </div>

              <template v-if="resolvedUrls[getPhotoKey(photo)] && !failedUrls[getPhotoKey(photo)]">
                <span class="absolute top-2 right-2 w-6 h-6 rounded-full bg-slate-950/50 text-white opacity-0 group-hover:opacity-100 transition flex items-center justify-center backdrop-blur-xs">
                  <Maximize2 class="w-3 h-3" />
                </span>
                <div class="absolute inset-x-0 bottom-0 bg-gradient-to-t from-slate-950/80 via-slate-950/35 to-transparent px-2.5 py-2 text-left">
                  <p class="text-[11px] font-bold text-white truncate">
                    {{ photo.class_name || `${l('Photo', 'Foto')} ${photo.globalIndex + 1}` }}
                  </p>
                </div>
              </template>
            </button>
          </div>
        </div>
      </section>
    </div>

    <!-- Row 2: Upcoming Classes & On Going Transaction -->
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-5 items-stretch">
      <!-- Upcoming Classes -->
      <section class="flex flex-col bg-white rounded-2xl border border-slate-200/80 shadow-[0_2px_14px_-6px_rgba(0,40,85,0.09)] hover:shadow-[0_8px_24px_-8px_rgba(0,103,172,0.14)] transition-shadow overflow-hidden">
        <div class="px-5 py-3.5 border-b border-slate-100 flex items-center justify-between gap-3">
          <div class="flex items-center gap-2.5 min-w-0">
            <span class="w-8 h-8 rounded-xl bg-[#EBF4FC] text-[#0067AC] flex items-center justify-center shrink-0">
              <CalendarDays class="w-4 h-4" />
            </span>
            <h2 class="text-sm font-extrabold text-[#002855] tracking-tight truncate">
              {{ l('Upcoming Classes', 'Kelas Mendatang') }}
            </h2>
          </div>

          <button
            type="button"
            @click="emit('navigate', 'classes')"
            class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-[11px] font-bold text-[#0067AC] hover:bg-[#EBF4FC] transition cursor-pointer shrink-0"
          >
            <span>{{ l('View More', 'Selengkapnya') }}</span>
            <ArrowRight class="w-3 h-3" />
          </button>
        </div>

        <div class="flex-1 p-4 flex flex-col justify-center bg-gradient-to-b from-white to-slate-50/60">
          <div
            v-if="visibleUpcoming.length === 0"
            class="flex-1 min-h-40 rounded-xl bg-slate-50/90 border border-dashed border-slate-200 flex flex-col items-center justify-center gap-2 px-4 py-8 text-center"
          >
            <div class="w-10 h-10 rounded-2xl bg-[#EBF4FC] text-[#0067AC] flex items-center justify-center">
              <CalendarClock class="w-5 h-5" />
            </div>
            <div>
              <p class="text-xs font-bold text-slate-700">
                {{ l('No upcoming classes scheduled', 'Belum ada kelas mendatang') }}
              </p>
              <p class="text-[11px] text-slate-400 mt-0.5">
                {{ l('Enrolled sessions waiting to start will appear here.', 'Jadwal kelas yang akan diikuti akan tampil di sini.') }}
              </p>
            </div>
          </div>

          <div v-else class="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <button
              v-for="(cls, idx) in visibleUpcoming"
              :key="cls.id"
              type="button"
              @click="emit('select-class', cls)"
              class="min-h-24 p-3.5 rounded-xl border text-left transition-all duration-150 hover:-translate-y-0.5 hover:shadow-sm flex flex-col justify-between gap-2.5 cursor-pointer focus:outline-none focus-visible:ring-2 focus-visible:ring-[#002855]"
              :class="getTileClasses(idx)"
            >
              <p class="text-xs font-extrabold leading-snug line-clamp-2">
                {{ cls.program_title }}
              </p>

              <div class="space-y-1 text-[11px] font-medium" :class="getTileSubtextClasses(idx)">
                <p class="flex items-center gap-1.5 truncate">
                  <CalendarDays class="w-3.5 h-3.5 shrink-0" :class="getTileIconClasses(idx)" />
                  <span class="truncate">{{ formatDateRange(cls.start_date, cls.end_date) }}</span>
                </p>
                <p class="flex items-center gap-1.5 truncate" :title="cls.location || l('Location TBD', 'Lokasi belum ditentukan')">
                  <MapPin class="w-3.5 h-3.5 shrink-0" :class="getTileIconClasses(idx)" />
                  <span class="truncate">{{ cls.location || l('Location TBD', 'Lokasi belum ditentukan') }}</span>
                </p>
              </div>
            </button>
          </div>
        </div>
      </section>

      <!-- On Going Transaction -->
      <section class="flex flex-col bg-white rounded-2xl border border-slate-200/80 shadow-[0_2px_14px_-6px_rgba(0,40,85,0.09)] hover:shadow-[0_8px_24px_-8px_rgba(0,103,172,0.14)] transition-shadow overflow-hidden">
        <div class="px-5 py-3.5 border-b border-slate-100 flex items-center justify-between gap-3">
          <div class="flex items-center gap-2.5 min-w-0">
            <span class="w-8 h-8 rounded-xl bg-[#EBF4FC] text-[#0067AC] flex items-center justify-center shrink-0">
              <Wallet class="w-4 h-4" />
            </span>
            <h2 class="text-sm font-extrabold text-[#002855] tracking-tight truncate">
              {{ l('On Going Transaction', 'Transaksi Berjalan') }}
            </h2>
          </div>

          <button
            type="button"
            @click="emit('navigate', 'transactions')"
            class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-[11px] font-bold text-[#0067AC] hover:bg-[#EBF4FC] transition cursor-pointer shrink-0"
          >
            <span>{{ l('View More', 'Selengkapnya') }}</span>
            <ArrowRight class="w-3 h-3" />
          </button>
        </div>

        <div class="flex-1 p-4 flex flex-col justify-center bg-gradient-to-b from-white to-slate-50/60">
          <div
            v-if="visibleOngoing.length === 0"
            class="flex-1 min-h-40 rounded-xl bg-slate-50/90 border border-dashed border-slate-200 flex flex-col items-center justify-center gap-2 px-4 py-8 text-center"
          >
            <div class="w-10 h-10 rounded-2xl bg-[#EBF4FC] text-[#0067AC] flex items-center justify-center">
              <ReceiptText class="w-5 h-5" />
            </div>
            <div>
              <p class="text-xs font-bold text-slate-700">
                {{ l('No ongoing transactions', 'Tidak ada transaksi berjalan') }}
              </p>
              <p class="text-[11px] text-slate-400 mt-0.5">
                {{ l('Active reimbursement claims in review will appear here.', 'Pengajuan klaim yang sedang diproses akan tampil di sini.') }}
              </p>
            </div>
          </div>

          <div v-else class="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <button
              v-for="(trx, idx) in visibleOngoing"
              :key="trx.id"
              type="button"
              @click="emit('select-transaction', trx)"
              class="min-h-24 p-3.5 rounded-xl border text-left transition-all duration-150 hover:-translate-y-0.5 hover:shadow-sm flex flex-col justify-between gap-2.5 cursor-pointer focus:outline-none focus-visible:ring-2 focus-visible:ring-[#002855]"
              :class="getTileClasses(idx)"
            >
              <p class="text-xs font-extrabold leading-snug line-clamp-2">
                {{ trx.class_name }}
              </p>

              <p class="text-sm font-extrabold font-mono tabular-nums" :class="idx === 0 ? 'text-white' : 'text-[#002855]'">
                {{ formatRupiah(trx.amount) }}
              </p>
            </button>
          </div>
        </div>
      </section>
    </div>
  </div>
</template>
