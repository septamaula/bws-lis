<script setup lang="ts">
import { onMounted, onUnmounted, ref } from 'vue';
import apiClient from '@/api/client';
import LoginPage from '@/pages/LoginPage.vue';
import LearnerDashboard from '@/pages/LearnerDashboard.vue';
import { resetLearnerPortalCache } from '@/composables/useLearnerData';
import type { LearnerUser } from '@/types/learner';

function loadSavedUser(): LearnerUser | null {
  try {
    const savedUser = sessionStorage.getItem('bws_pwa_user');
    const savedToken = sessionStorage.getItem('bws_pwa_token');
    return savedUser && savedToken ? (JSON.parse(savedUser) as LearnerUser) : null;
  } catch {
    return null;
  }
}

const user = ref<LearnerUser | null>(loadSavedUser());

function onUnauthorized() {
  resetLearnerPortalCache();
  user.value = null;
}

onMounted(async () => {
  window.addEventListener('bws-pwa-unauthorized', onUnauthorized);

  // Seamless SSO handoff from Superapps Login selector
  const hashParams = new URLSearchParams((window.location.hash || '').replace(/^#/, ''));
  const ssoToken = hashParams.get('sso_token');
  if (ssoToken) {
    try {
      const { data } = await apiClient.get('/auth/me', {
        headers: { Authorization: `Bearer ${ssoToken}` },
      });
      if (data?.user && data.user.can_access_employee_portal !== false) {
        sessionStorage.setItem('bws_pwa_token', ssoToken);
        sessionStorage.setItem('bws_pwa_user', JSON.stringify(data.user));
        user.value = data.user;
      }
    } catch {
      // Fall back to login form
    }
    window.history.replaceState(null, '', window.location.pathname);
  }
});

onUnmounted(() => {
  window.removeEventListener('bws-pwa-unauthorized', onUnauthorized);
});

function handleLogout() {
  resetLearnerPortalCache();
  user.value = null;
}

function handleLoginSuccess(loggedUser: LearnerUser) {
  user.value = loggedUser;
}
</script>

<template>
  <LearnerDashboard
    v-if="user"
    :user="user"
    @logout="handleLogout"
  />
  <LoginPage
    v-else
    @login-success="handleLoginSuccess"
  />
</template>
