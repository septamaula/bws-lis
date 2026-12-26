import { defineStore } from 'pinia';
import { ref, computed } from 'vue';
import apiClient from '@/api/client';
import { resetLearnerPortalCache } from '@/composables/useLearnerData';

export const useAuthStore = defineStore('auth', () => {
  const getStoredToken = () =>
    localStorage.getItem('bws_fe_token') || sessionStorage.getItem('bws_fe_token') || '';

  const getStoredUser = () => {
    const raw = localStorage.getItem('bws_fe_user') || sessionStorage.getItem('bws_fe_user');
    try {
      return raw ? JSON.parse(raw) : null;
    } catch {
      return null;
    }
  };

  const user = ref(getStoredUser());
  const token = ref(getStoredToken());

  const isAuthenticated = computed(() => Boolean(token.value && user.value));

  // Single sign-in for both portals. The backend (AuthApiController::login)
  // is the source of truth for who may enter which app via target_app.
  const canAccessSuperapp = computed(() => Boolean(user.value?.can_access_superapp));
  const canAccessEmployee = computed(() => Boolean(user.value?.can_access_employee_portal));

  function hasPermission(controllerKey) {
    if (!user.value) return false;
    if (user.value.is_admin || user.value.role_name === 'Super Admin') return true;
    const keys = user.value.access_keys;
    if (Array.isArray(keys)) {
      if (keys.includes('*')) return true;
      return keys.includes(controllerKey);
    }
    return false;
  }

  function setSession(userData, newToken, rememberMe = true) {
    user.value = userData;
    token.value = newToken;

    // Clear old keys to avoid mismatch
    localStorage.removeItem('bws_fe_user');
    localStorage.removeItem('bws_fe_token');
    sessionStorage.removeItem('bws_fe_user');
    sessionStorage.removeItem('bws_fe_token');

    const storage = rememberMe ? localStorage : sessionStorage;
    storage.setItem('bws_fe_user', JSON.stringify(userData));
    storage.setItem('bws_fe_token', newToken);
  }

  function clearSession() {
    user.value = null;
    token.value = '';
    localStorage.removeItem('bws_fe_user');
    localStorage.removeItem('bws_fe_token');
    sessionStorage.removeItem('bws_fe_user');
    sessionStorage.removeItem('bws_fe_token');
    resetLearnerPortalCache();
  }

  async function login(email, password, rememberMe = true, targetApp = null) {
    const payload = { email, password };
    if (targetApp) payload.target_app = targetApp;
    const { data } = await apiClient.post('/auth/login', payload);
    setSession(data.user, data.token, rememberMe);
    return data;
  }

  async function checkSession() {
    if (!token.value) {
      clearSession();
      return null;
    }
    try {
      const { data } = await apiClient.get('/auth/me');
      if (data.user) {
        user.value = data.user;
        const isPersisted = Boolean(localStorage.getItem('bws_fe_token'));
        const storage = isPersisted ? localStorage : sessionStorage;
        storage.setItem('bws_fe_user', JSON.stringify(data.user));
        return data.user;
      }
    } catch {
      clearSession();
      return null;
    }
  }

  async function switchRole(roleName) {
    const { data } = await apiClient.post('/auth/switch-role', { role_name: roleName });
    const isPersisted = Boolean(localStorage.getItem('bws_fe_token'));
    setSession(data.user, data.token, isPersisted);
    return data;
  }

  async function logout() {
    try {
      await apiClient.post('/auth/logout');
    } catch (err) {
      console.warn('Logout API failed:', err);
    } finally {
      clearSession();
    }
  }

  return {
    user,
    token,
    isAuthenticated,
    canAccessSuperapp,
    canAccessEmployee,
    hasPermission,
    setSession,
    clearSession,
    login,
    checkSession,
    switchRole,
    logout,
  };
});

