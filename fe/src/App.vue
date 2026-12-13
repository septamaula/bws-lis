<script setup>
import AppConfirmDialog from '@/components/AppConfirmDialog.vue'
import AppTruncateTooltip from '@/components/AppTruncateTooltip.vue'
</script>

<template>
  <router-view />
  <AppConfirmDialog />
  <AppTruncateTooltip />
</template>
