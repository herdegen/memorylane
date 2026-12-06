<template>
  <Head :title="$t('Historique — :title', { title: story.title })" />
  <AppLayout>
    <div class="max-w-3xl mx-auto px-4 sm:px-6 pt-4 sm:pt-8 pb-24 flex flex-col gap-6">
      <div class="flex items-center justify-between gap-3 text-sm">
        <Link :href="`/stories/${story.id}`" class="text-surface-500 hover:text-brand-700">← {{ $t('Retour à l’histoire') }}</Link>
        <Link :href="`/stories/${story.id}/edit`" class="btn-secondary btn-sm">{{ $t('Modifier') }}</Link>
      </div>

      <header class="flex flex-col gap-2">
        <h1 class="font-display text-3xl font-bold text-surface-900">{{ $t('Historique') }}</h1>
        <p class="text-surface-600">
          {{ story.title }} ·
          {{ $t('Chaque enregistrement est gardé. Revenir à une version ne supprime rien : la version actuelle reste dans la liste.') }}
        </p>
      </header>

      <ol class="flex flex-col gap-3">
        <li
          v-for="v in versions"
          :key="v.id"
          class="rounded-2xl border bg-white dark:bg-surface-50 p-4 sm:p-5 flex flex-col gap-2"
          :class="v.current ? 'border-brand-300 shadow-warm-sm' : 'border-surface-200'"
        >
          <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1">
            <p class="font-semibold text-surface-900">
              {{ formatDateTime(v.created_at) }}
              <span v-if="v.user" class="font-normal text-surface-600">· {{ v.user }}</span>
            </p>
            <span v-if="v.current" class="px-2 py-0.5 rounded-full bg-brand-100 text-brand-800 dark:bg-brand-500/15 dark:text-brand-200 text-xs font-semibold">{{ $t('Version actuelle') }}</span>
          </div>

          <p class="text-sm text-surface-600">
            <template v-if="v.reason === 'initial'">{{ $t('Version d’origine, avant l’historique') }}</template>
            <template v-else-if="v.reason === 'restore'">{{ $t('Retour à la version du :date', { date: formatDateTime(v.restored_from) }) }}</template>
            <template v-else-if="!v.changes.length">{{ $t('Première version') }}</template>
            <template v-else>{{ v.changes.join(' · ') }}</template>
          </p>
          <p class="text-xs text-surface-500">
            {{ $tc(':count chapitre|:count chapitres', v.chapters_count) }} · {{ $tc(':count mot|:count mots', v.words) }}
          </p>

          <div class="flex flex-wrap gap-2 pt-1">
            <button type="button" class="btn-secondary btn-sm" @click="open = open === v.id ? null : v.id">
              {{ open === v.id ? $t('Masquer') : $t('Lire cette version') }}
            </button>
            <button v-if="!v.current" type="button" class="btn-secondary btn-sm" :disabled="restoring" @click="restore(v)">
              ↺ {{ $t('Revenir à cette version') }}
            </button>
          </div>

          <!-- Aperçu en texte de la version -->
          <div v-if="open === v.id" class="mt-2 pt-3 border-t border-surface-200 flex flex-col gap-4">
            <h2 class="font-display text-2xl font-bold text-surface-900">{{ v.snapshot.title }}</h2>
            <p v-if="v.snapshot.summary" class="text-surface-700 italic">{{ v.snapshot.summary }}</p>
            <section v-for="(c, ci) in v.snapshot.chapters" :key="ci" class="flex flex-col gap-2">
              <h3 class="font-display text-lg font-semibold text-surface-900">
                {{ c.title }} <span v-if="c.when_label" class="text-sm font-normal text-surface-500">· {{ c.when_label }}</span>
              </h3>
              <template v-for="(b, bi) in c.blocks" :key="bi">
                <p v-if="b.type === 'text'" class="text-surface-800 whitespace-pre-line">{{ b.text }}</p>
                <blockquote v-else-if="b.type === 'quote'" class="border-l-4 border-brand-200 pl-3 text-surface-700 italic">
                  {{ b.text }}<span v-if="b.cite" class="not-italic text-sm text-surface-500"> — {{ b.cite }}</span>
                </blockquote>
                <p v-else-if="b.type === 'media'" class="text-sm text-surface-500">🖼 {{ b.text || $t('Document') }}</p>
              </template>
            </section>
          </div>
        </li>
      </ol>
    </div>
  </AppLayout>
</template>

<script setup>
import { ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import { useConfirm } from '@/Composables/useConfirm';
import { formatDateTime } from '@/utils/format';
import { t } from '@/i18n';

const props = defineProps({
  story: { type: Object, required: true },
  versions: { type: Array, required: true },
});

const open = ref(null);
const restoring = ref(false);
const { confirm } = useConfirm();

const restore = async (v) => {
  const ok = await confirm({
    title: t('Revenir à cette version ?'),
    message: t('L’histoire redevient celle du :date. La version actuelle reste dans l’historique : on pourra y revenir.', { date: formatDateTime(v.created_at) }),
    confirmLabel: t('Revenir à cette version'),
  });
  if (!ok) return;
  restoring.value = true;
  router.post(`/stories/${props.story.id}/versions/${v.id}/restore`, {}, {
    preserveScroll: true,
    onFinish: () => { restoring.value = false; },
  });
};
</script>
