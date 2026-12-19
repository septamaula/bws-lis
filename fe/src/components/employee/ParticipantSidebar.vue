<script setup>
import { computed } from 'vue';
import { LayoutDashboard, Calendar, Receipt, LogOut, X } from 'lucide-vue-next';
import { useI18n } from '@/i18n';

const props = defineProps({
  activeTab: {
    type: String,
    required: true,
  },
  mobileOpen: {
    type: Boolean,
    default: false,
  },
});

const emit = defineEmits(['navigate', 'logout', 'close-mobile']);

const { l } = useI18n();
const baseUrl = import.meta.env.BASE_URL || '/';

const isClassesGroupActive = computed(() =>
  ['classes', 'tasks', 'certificates'].includes(props.activeTab)
);

const navItems = computed(() => [
  {
    id: 'dashboard',
    label: l('Dashboard', 'Dasbor'),
    icon: LayoutDashboard,
    isActive: props.activeTab === 'dashboard',
  },
  {
    id: 'classes',
    label: l('My Classes', 'Kelas Saya'),
    icon: Calendar,
    isActive: isClassesGroupActive.value,
  },
  {
    id: 'transactions',
    label: l('Transaction', 'Transaksi'),
    icon: Receipt,
    isActive: props.activeTab === 'transactions',
  },
]);

function handleSelect(tabId) {
  emit('navigate', tabId);
  emit('close-mobile');
}

function handleLogout() {
  emit('close-mobile');
  emit('logout');
}
</script>

<template>
  <div class="contents">
    <!-- Mobile Drawer Backdrop -->
    <div
      v-if="mobileOpen"
      class="fixed inset-0 z-40 bg-slate-950/60 backdrop-blur-xs md:hidden"
      @click="emit('close-mobile')"
    ></div>

    <!-- Sidebar Rail (Desktop fixed-left + Mobile slide-over) -->
    <aside
      class="fixed md:sticky top-0 left-0 z-50 md:z-30 h-screen w-64 shrink-0 flex flex-col justify-between bg-gradient-to-b from-[#005C9E] via-[#004A84] to-[#002855] text-white shadow-xl md:shadow-[4px_0_24px_-8px_rgba(0,40,85,0.28)] transition-transform duration-200 ease-out overflow-hidden"
      :class="mobileOpen ? 'translate-x-0' : '-translate-x-full md:translate-x-0'"
      :aria-label="l('Participant navigation', 'Navigasi peserta')"
    >
      <!-- Subtle BWS Corporate Wave Watermark -->
      <svg
        class="pointer-events-none select-none absolute -bottom-2 right-0 w-full h-44 opacity-[0.08]"
        viewBox="0 0 260 180"
        fill="none"
        preserveAspectRatio="none"
        aria-hidden="true"
      >
        <path d="M0 150 C80 110 170 40 260 15 L260 180 L0 180 Z" fill="#FFFFFF" />
        <path d="M0 170 C100 130 190 75 260 65 L260 180 L0 180 Z" fill="#38BDF8" />
      </svg>

      <!-- Top Brand & Navigation -->
      <div class="relative z-10 flex flex-col flex-1 overflow-y-auto px-5 py-6 gap-8">
        <!-- Brand Header -->
        <div class="flex items-start justify-between gap-3 pb-5 border-b border-white/12">
          <button
            type="button"
            @click="handleSelect('dashboard')"
            class="flex flex-col items-start text-left gap-3.5 cursor-pointer group focus:outline-none"
          >
            <div class="bg-white rounded-xl px-3 py-1.5 shadow-sm ring-1 ring-white/40">
              <img
                :src="`${baseUrl}images/bws-logo-primary.png`"
                alt="Bank Woori Saudara"
                class="h-6 w-auto object-contain"
              />
            </div>
            <div>
              <span class="block text-[15px] font-extrabold leading-snug tracking-tight text-white group-hover:text-sky-100 transition">
                Learning Integrated System
              </span>
              <span class="block text-[10px] font-medium uppercase tracking-[0.14em] text-sky-200/80 mt-0.5">
                {{ l('Participant Portal', 'Portal Peserta') }}
              </span>
            </div>
          </button>

          <button
            type="button"
            @click="emit('close-mobile')"
            class="md:hidden w-8 h-8 rounded-full bg-white/15 hover:bg-white/25 flex items-center justify-center text-white cursor-pointer shrink-0"
            :aria-label="l('Close menu', 'Tutup menu')"
          >
            <X class="w-4 h-4" />
          </button>
        </div>

        <!-- Primary Navigation (3 Menu Items matching Wireframe) -->
        <nav class="flex flex-col gap-1.5" :aria-label="l('Main menu', 'Menu utama')">
          <button
            v-for="item in navItems"
            :key="item.id"
            type="button"
            @click="handleSelect(item.id)"
            class="relative w-full flex items-center gap-3 px-4 py-3 rounded-xl text-sm transition-all duration-150 cursor-pointer text-left focus:outline-none focus-visible:ring-2 focus-visible:ring-white/80"
            :class="item.isActive
              ? 'bg-white text-[#003876] font-bold shadow-[0_6px_18px_-6px_rgba(0,24,56,0.45)]'
              : 'text-white/82 hover:bg-white/10 hover:text-white font-medium'"
            :aria-current="item.isActive ? 'page' : undefined"
          >
            <span
              v-if="item.isActive"
              class="absolute left-0 top-1/2 -translate-y-1/2 w-1 h-5 rounded-r-full bg-[#00A0E9]"
              aria-hidden="true"
            ></span>
            <component
              :is="item.icon"
              class="w-[18px] h-[18px] shrink-0"
              :class="item.isActive ? 'text-[#0067AC]' : 'text-sky-200/90'"
            />
            <span>{{ item.label }}</span>
          </button>
        </nav>
      </div>

      <!-- Bottom Pinned Log Out -->
      <div class="relative z-10 px-5 py-5 border-t border-white/12 bg-black/10 backdrop-blur-[2px]">
        <button
          type="button"
          @click="handleLogout"
          class="w-full flex items-center gap-3 px-4 py-2.5 rounded-xl text-sm font-semibold text-white/90 hover:bg-rose-500/20 hover:text-white transition cursor-pointer focus:outline-none focus-visible:ring-2 focus-visible:ring-white/80"
        >
          <LogOut class="w-4 h-4 shrink-0" />
          <span>{{ l('Log Out', 'Keluar') }}</span>
        </button>
      </div>
    </aside>
  </div>
</template>
