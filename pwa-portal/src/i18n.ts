import { computed, ref } from 'vue';

export type Locale = 'en' | 'id';

const STORAGE_KEY = 'bws_lis_locale';

function getInitialLocale(): Locale {
  try {
    const saved = localStorage.getItem(STORAGE_KEY);
    if (saved === 'en' || saved === 'id') {
      return saved;
    }
  } catch {
    // ignore storage errors
  }
  return 'en';
}

const locale = ref<Locale>(getInitialLocale());

if (typeof document !== 'undefined') {
  document.documentElement.lang = locale.value;
}

function interpolate(str: string, params?: Record<string, string | number>): string {
  if (!params) return str;
  return str.replace(/\{(\w+)\}/g, (_, k) => (params[k] !== undefined ? String(params[k]) : `{${k}}`));
}

export function setLocale(lang: Locale) {
  if (lang !== 'en' && lang !== 'id') return;
  locale.value = lang;
  try {
    localStorage.setItem(STORAGE_KEY, lang);
  } catch {
    // ignore storage errors
  }
  if (typeof document !== 'undefined') {
    document.documentElement.lang = lang;
  }
}

export function toggleLocale() {
  setLocale(locale.value === 'en' ? 'id' : 'en');
}

export function l(en: string, id?: string, params?: Record<string, string | number>): string {
  const raw = locale.value === 'id' ? (id ?? en) : en;
  return interpolate(raw, params);
}

export function useI18n() {
  return {
    locale,
    isEn: computed(() => locale.value === 'en'),
    isId: computed(() => locale.value === 'id'),
    setLocale,
    toggleLocale,
    l,
  };
}
