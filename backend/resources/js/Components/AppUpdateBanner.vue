<template>
  <!-- Application du téléphone installée hors du Play Store : c'est à nous de
       signaler une nouvelle version. /application s'ouvre dans le navigateur,
       qui la télécharge et l'installe par-dessus. -->
  <div v-if="version && !dismissed" class="card card--padded flex flex-wrap items-center gap-x-4 gap-y-3">
    <div class="flex-1 min-w-48">
      <p class="font-semibold text-surface-900">{{ $t("Une nouvelle version de l'application est prête") }}</p>
      <p class="text-sm text-surface-600">{{ $t('Version :version. Vos photos et votre connexion sont conservées.', { version }) }}</p>
    </div>
    <div class="flex items-center gap-2">
      <a href="/application" class="btn-primary">{{ $t('Mettre à jour') }}</a>
      <button type="button" class="btn-ghost text-sm" @click="dismissed = true">{{ $t('Plus tard') }}</button>
    </div>
  </div>
</template>

<script setup>
import { computed, ref } from 'vue';
import { usePage } from '@inertiajs/vue3';

const page = usePage();
const version = computed(() => page.props.app_update);
const dismissed = ref(false);
</script>
