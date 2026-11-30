<script setup lang="ts">
import { onMounted, onUnmounted, ref } from 'vue';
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

onMounted(() => {
  window.addEventListener('bws-pwa-unauthorized', onUnauthorized);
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
