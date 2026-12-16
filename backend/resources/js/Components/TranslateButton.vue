<template>
  <!-- Bouton « Traduire en … » d'un contenu écrit par la famille. -->
  <div v-if="tr.enabled.value" class="flex flex-wrap items-center gap-x-3 gap-y-1 text-sm">
    <button
      type="button"
      class="inline-flex items-center gap-1.5 rounded-full border border-surface-200 bg-white px-3 py-1 font-semibold text-surface-700 hover:border-brand-400 hover:text-brand-700 disabled:opacity-60 dark:bg-surface-50"
      :disabled="tr.loading.value"
      :aria-pressed="tr.shown.value"
      @click="tr.toggle()"
    >
      <span aria-hidden="true">🌐</span>
      <template v-if="tr.loading.value">{{ $t('Traduction…') }}</template>
      <template v-else-if="tr.shown.value">{{ $t('Voir l’original') }}</template>
      <template v-else>{{ $t('Traduire en :language', { language: tr.languageName.value }) }}</template>
    </button>
    <span v-if="tr.shown.value" class="text-xs text-surface-500">{{ $t('Traduit automatiquement (DeepL) : le sens peut être approximatif.') }}</span>
    <span v-if="tr.error.value" class="text-xs text-red-600 dark:text-red-400">{{ tr.error.value }}</span>
  </div>
</template>

<script setup>
defineProps({
  // Résultat de useContentTranslation().
  tr: { type: Object, required: true },
});
</script>
