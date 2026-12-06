<template>
  <section class="doc-reader bg-page rounded-xl shadow-xs border border-surface-200 overflow-clip" :style="{ '--fs': fs }">
    <!-- En-tête : titre, d'où vient le texte, actions -->
    <header class="px-4 sm:px-6 pt-4 pb-3 border-b border-surface-200 flex flex-col lg:flex-row lg:items-end gap-3 lg:gap-6">
      <div class="min-w-0 flex-1">
        <p class="text-[11.5px] font-bold uppercase tracking-wider text-brand-700 dark:text-brand-300">{{ $t('Document') }}</p>
        <h1 class="font-display font-bold text-xl sm:text-2xl leading-tight text-surface-900 mt-1 mb-2 text-balance">{{ title }}</h1>
        <div class="flex flex-wrap gap-1.5">
          <span class="doc-badge">{{ kindLabel }}</span>
          <span v-if="bilingual" class="doc-badge">{{ $t(':lang → traduit en français', { lang: originalName }) }}</span>
          <span v-if="!hasText" class="doc-badge">{{ $t('Pas encore de texte') }}</span>
          <span v-else-if="isOcr && !reviewed" class="doc-badge doc-badge--warn">🤖 {{ $t('Lu automatiquement · à relire') }}</span>
          <span v-else-if="isOcr" class="doc-badge doc-badge--ok">✓ {{ reviewed.by ? $t('Lu automatiquement · relu par :name', { name: reviewed.by }) : $t('Lu automatiquement · relu') }}</span>
          <span v-else class="doc-badge doc-badge--ok">✍️ {{ reviewed ? $t('Saisi à la main · relu') : $t('Saisi à la main') }}</span>
          <button v-if="openNotes.length" type="button" class="doc-badge doc-badge--warn" @click="goToFirstNote">
            ⚑ {{ $tc(':count doute signalé|:count doutes signalés', openNotes.length) }}
          </button>
          <span v-if="correctedCount" class="doc-badge">{{ $tc(':count passage corrigé|:count passages corrigés', correctedCount) }}</span>
        </div>
      </div>
      <div class="flex flex-wrap gap-2 shrink-0">
        <button type="button" class="doc-btn" @click="$emit('details')">{{ $t('Personnes, moments, histoires…') }}</button>
        <a :href="`/media/${media.id}/download`" class="doc-btn">⬇ {{ isPdf ? $t('PDF') : $t('Fichier') }}</a>
      </div>
    </header>

    <!-- Téléphone : texte, page ou les deux -->
    <div class="lg:hidden px-3 pt-2.5">
      <div class="doc-seg w-full" role="group" :aria-label="$t('Affichage')">
        <button v-for="v in mobileViews" :key="v.key" type="button" class="flex-1" :aria-pressed="mview === v.key" @click="mview = v.key">{{ v.label }}</button>
      </div>
    </div>

    <!-- Barre d'outils -->
    <div class="flex flex-wrap items-center gap-2 lg:gap-3 px-3 sm:px-6 py-2 border-b border-surface-200 bg-white">
      <div v-if="pageNumbers.length > 1" class="hidden lg:flex items-center gap-1 text-sm font-semibold">
        <button type="button" class="doc-round" :disabled="pageIndex === 0" :aria-label="$t('Page précédente')" @click="go(-1)">‹</button>
        <span class="px-1 tabular-nums">{{ $t('Page :n / :total', { n: currentN, total: pageNumbers.length }) }}</span>
        <button type="button" class="doc-round" :disabled="pageIndex === pageNumbers.length - 1" :aria-label="$t('Page suivante')" @click="go(1)">›</button>
      </div>
      <div v-if="bilingual" class="doc-seg" role="group" :aria-label="$t('Langue')">
        <button type="button" :aria-pressed="lang === 'original'" @click="lang = 'original'">{{ originalName }}</button>
        <button type="button" :aria-pressed="lang === 'translation'" @click="lang = 'translation'">{{ $t('Français') }}</button>
        <button type="button" :aria-pressed="lang === 'both'" @click="lang = 'both'">{{ $t('Les deux') }}</button>
      </div>
      <label v-if="hasText" class="doc-search order-last lg:order-none w-full lg:w-64">
        <span aria-hidden="true">🔍</span>
        <input v-model="q" type="search" :placeholder="$t('Chercher dans le texte…')" :aria-label="$t('Chercher dans le texte')" />
      </label>
      <p v-if="searching" class="order-last basis-full text-xs text-surface-500 leading-6" aria-live="polite">
        {{ $tc(':count résultat|:count résultats', totalHits) }}{{ bilingual ? ' ' + $t('(dans les deux langues)') : '' }}
        <template v-if="paged && hitPages.length">
          ·
          <button
            v-for="h in hitPages"
            :key="h.key"
            type="button"
            class="ml-1 font-semibold text-brand-700 dark:text-brand-300 hover:underline"
            @click="goToHit(h)"
          >{{ h.n === null ? $t('présentation') : $t('p. :n', { n: h.n }) }} ({{ h.count }})</button>
        </template>
      </p>
      <span class="grow hidden lg:block" />
      <div class="hidden lg:block">
        <div class="doc-seg" role="group" :aria-label="$t('Taille du texte')">
          <button type="button" :aria-label="$t('Texte plus petit')" @click="setFs(-0.1)">A−</button>
          <button type="button" :aria-label="$t('Texte plus grand')" @click="setFs(0.1)">A+</button>
        </div>
      </div>
    </div>

    <!-- Corps : miniatures | page | texte -->
    <div class="doc-body" :class="{ 'doc-body--thumbs': viewerPages.length > 1 }">
      <nav v-if="viewerPages.length > 1" class="doc-thumbs hidden lg:flex" :aria-label="$t('Pages')">
        <button
          v-for="(vp, i) in viewerPages"
          :key="vp.n"
          type="button"
          class="doc-thumb"
          :class="{ 'is-on': vp.n === currentN, 'has-note': pagesWithNotes.has(vp.n) }"
          :aria-label="$t('Page :n', { n: vp.n })"
          :aria-current="vp.n === currentN ? 'page' : undefined"
          @click="goTo(pageNumbers.indexOf(vp.n) >= 0 ? pageNumbers.indexOf(vp.n) : i)"
        >
          <img :src="vp.url" alt="" loading="lazy" decoding="async" />
          <span>{{ vp.n }}</span>
        </button>
      </nav>

      <div
        v-if="currentImage"
        ref="viewerEl"
        class="doc-viewer"
        :class="{ 'max-lg:hidden': mview === 'text', 'doc-viewer--split': mview === 'both' }"
      >
        <div class="doc-zoom">
          <button type="button" :aria-label="$t('Agrandir la page')" @click="zoom = Math.min(3, zoom + 0.5)">+</button>
          <button type="button" :aria-label="$t('Réduire la page')" :disabled="zoom <= 1" @click="zoom = Math.max(1, zoom - 0.5)">−</button>
        </div>
        <img :src="currentImage.url" :alt="$t('Page :n du document', { n: currentN })" :style="{ width: `${zoom * 100}%` }" />
      </div>

      <div ref="textEl" class="doc-text" :class="{ 'max-lg:hidden': mview === 'page' }">
        <!-- Lu automatiquement, pas encore relu -->
        <div v-if="hasText && isOcr && !reviewed" class="mb-5 flex flex-col sm:flex-row sm:items-center gap-3 rounded-xl border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-surface-700 dark:border-amber-500/40 dark:bg-amber-500/10">
          <span aria-hidden="true">🤖</span>
          <p class="flex-1">
            <b class="text-surface-900">{{ $t('Lu automatiquement.') }}</b>
            {{ $t('Les mots coupés en fin de ligne sont déjà recollés ; ceux soulignés en pointillé semblent mal lus. Corrigez ce qui ne va pas, puis marquez le texte comme relu.') }}
          </p>
          <button v-if="canEdit" type="button" class="doc-btn self-start sm:self-auto" :disabled="busy" @click="setReviewed(true)">✓ {{ $t('Marquer comme relu') }}</button>
        </div>

        <!-- Pas de texte -->
        <div v-if="!hasText" class="py-10 text-center">
          <p class="font-display text-xl text-surface-900">{{ $t('Personne n’a encore saisi le texte de ce document.') }}</p>
          <p class="mt-2 text-sm text-surface-500">{{ $t('Si vous savez le lire, recopiez-le : il deviendra cherchable par toute la famille.') }}</p>
          <Link v-if="canEdit" :href="`/media/${media.id}?edit=1`" class="doc-btn doc-btn--primary mt-4">{{ $t('Saisir le texte') }}</Link>
        </div>

        <template v-else>
          <!-- Remarques sur l'ensemble du document -->
          <div v-if="looseNotes.length" class="mb-5">
            <p class="text-[11.5px] font-bold uppercase tracking-wider text-surface-500 mb-2">{{ $t('Remarques sur le document') }}</p>
            <DocumentNote v-for="n in looseNotes" :key="n.id" :note="n" :can-edit="canEdit" @resolve="resolveNote" @remove="removeNote" />
          </div>

          <!-- Présentation (avant la première page), repliée -->
          <details v-if="paged && intro.length && (pageIndex === 0 || introHits)" class="mb-5 rounded-xl border border-surface-200 bg-white px-4 py-2.5" :open="introHits > 0">
            <summary class="cursor-pointer text-sm font-semibold text-surface-700">{{ $t('À propos de cette transcription') }}</summary>
            <div class="mt-2">
              <DocumentParagraph v-for="p in intro" :key="p.i" v-bind="paraProps(p)" v-on="paraEvents" />
            </div>
          </details>

          <h2 class="font-display text-xl text-surface-900">
            <template v-if="paged">{{ $t('Page :n', { n: currentN }) }} <span class="font-sans text-sm font-medium text-surface-500">{{ $t('sur :total', { total: pageTotal }) }}</span></template>
            <template v-else>{{ $t('Texte du document') }}</template>
          </h2>
          <p class="text-xs text-surface-500 mb-4">{{ subtitle }}</p>

          <p v-if="paged && !pageParas.length" class="text-sm text-surface-500 italic">{{ $t('Pas de texte pour cette page.') }}</p>

          <!-- Les deux langues côte à côte (ordinateur) ou l'une sous l'autre -->
          <div v-else-if="bilingual && lang === 'both'" class="grid grid-cols-1 xl:grid-cols-2 gap-x-6">
            <div>
              <p class="doc-col-title">{{ originalName }}</p>
              <DocumentParagraph v-for="p in origParas" :key="p.i" v-bind="paraProps(p)" v-on="paraEvents" />
            </div>
            <div class="max-xl:mt-4 max-xl:pt-4 max-xl:border-t max-xl:border-surface-200">
              <p class="doc-col-title">{{ $t('Français') }}</p>
              <DocumentParagraph v-for="p in transParas" :key="p.i" v-bind="paraProps(p)" v-on="paraEvents" />
            </div>
          </div>
          <div v-else>
            <DocumentParagraph v-for="p in shownParas" :key="p.i" v-bind="paraProps(p)" v-on="paraEvents" />
          </div>

          <div class="mt-8 pt-4 border-t border-surface-200 flex flex-wrap items-center gap-3 text-sm">
            <template v-if="pageNumbers.length > 1">
              <button type="button" class="doc-btn" :disabled="pageIndex === 0" @click="go(-1)">← {{ $t('Page :n', { n: pageNumbers[pageIndex - 1] ?? '' }) }}</button>
              <button type="button" class="doc-btn" :disabled="pageIndex === pageNumbers.length - 1" @click="go(1)">{{ $t('Page :n', { n: pageNumbers[pageIndex + 1] ?? '' }) }} →</button>
            </template>
            <span class="grow" />
            <template v-if="canEdit">
              <button type="button" class="text-brand-700 dark:text-brand-300 font-semibold hover:underline" @click="openFlag(null)">⚑ {{ $t('Remarque sur tout le document') }}</button>
              <Link :href="`/media/${media.id}?edit=1`" class="text-surface-500 hover:text-surface-800 hover:underline">{{ $t('Modifier tout le texte') }}</Link>
              <button v-if="reviewed && isOcr" type="button" class="text-surface-500 hover:text-surface-800 hover:underline" :disabled="busy" @click="setReviewed(false)">{{ $t('Remettre « à relire »') }}</button>
            </template>
          </div>
        </template>
      </div>
    </div>

    <!-- Téléphone : changer de page en bas de l'écran -->
    <div v-if="pageNumbers.length > 1" class="lg:hidden sticky bottom-[calc(4rem+env(safe-area-inset-bottom))] sm:bottom-0 z-10 flex items-center justify-between gap-2 border-t border-surface-200 bg-white px-3 py-2 pb-[max(0.5rem,env(safe-area-inset-bottom))] text-sm font-semibold">
      <button type="button" class="doc-btn" :disabled="pageIndex === 0" @click="go(-1)">‹ {{ $t('Page') }}</button>
      <span class="tabular-nums">{{ $t('Page :n / :total', { n: currentN, total: pageNumbers.length }) }}</span>
      <button type="button" class="doc-btn" :disabled="pageIndex === pageNumbers.length - 1" @click="go(1)">{{ $t('Page') }} ›</button>
    </div>

    <!-- Signaler un doute -->
    <BaseModal v-if="flag" max-width="md" @close="flag = null">
      <div class="p-5">
        <h3 class="font-display text-xl text-surface-900">{{ flag.paragraph === null ? $t('Remarque sur le document') : $t('Signaler un doute') }}</h3>
        <p class="mt-1 mb-3 text-sm text-surface-500">{{ $t('Visible par toute la famille, en marge du texte. Quelqu’un qui sait lire pourra corriger ou répondre.') }}</p>
        <blockquote v-if="flag.excerpt" class="mb-3 border-l-2 border-surface-300 pl-3 text-sm italic text-surface-600 line-clamp-3">{{ flag.excerpt }}</blockquote>
        <div class="flex flex-wrap gap-1.5 mb-3" role="group" :aria-label="$t('Type de doute')">
          <button
            v-for="k in kinds"
            :key="k.key"
            type="button"
            class="rounded-full border px-3 py-1.5 text-sm font-semibold"
            :class="flag.kind === k.key ? 'bg-surface-900 border-surface-900 text-white dark:bg-surface-100 dark:text-surface-900' : 'border-surface-300 text-surface-600'"
            :aria-pressed="flag.kind === k.key"
            @click="flag.kind = k.key"
          >{{ k.label }}</button>
        </div>
        <textarea
          v-model="flag.body"
          rows="3"
          class="w-full rounded-lg border-surface-300 text-sm"
          :placeholder="$t('Par exemple : « vache » plutôt que « veau » ; ou : la date ne colle pas avec la lettre de 1818.')"
        />
        <div class="mt-4 flex justify-end gap-2">
          <button type="button" class="doc-btn" @click="flag = null">{{ $t('Annuler') }}</button>
          <button type="button" class="doc-btn doc-btn--primary" :disabled="busy || (flag.kind === 'other' && !flag.body.trim())" @click="saveFlag">{{ $t('Signaler') }}</button>
        </div>
      </div>
    </BaseModal>

    <!-- Téléphone : actions sur un paragraphe -->
    <BaseModal v-if="sheet !== null" max-width="md" @close="sheet = null">
      <div class="py-2">
        <button v-if="canEdit" type="button" class="doc-sheet-btn" @click="startEdit(sheet); sheet = null">✎ {{ $t('Corriger ce passage') }}</button>
        <button v-if="canEdit" type="button" class="doc-sheet-btn" @click="openFlag(sheet); sheet = null">⚑ {{ $t('Signaler un doute') }}</button>
        <button v-if="versions[sheet]?.length" type="button" class="doc-sheet-btn" @click="toggleVersions(sheet); sheet = null">🕘 {{ $t('Versions de ce passage') }}</button>
        <button type="button" class="doc-sheet-btn" @click="copy(sheet); sheet = null">⧉ {{ $t('Copier') }}</button>
        <button type="button" class="doc-sheet-btn text-surface-500" @click="sheet = null">{{ $t('Annuler') }}</button>
      </div>
    </BaseModal>
  </section>
</template>

<script setup>
import { computed, nextTick, ref, watch } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import axios from 'axios';
import BaseModal from '@/Components/BaseModal.vue';
import DocumentNote from '@/Components/DocumentNote.vue';
import DocumentParagraph from '@/Components/DocumentParagraph.vue';
import { useToast } from '@/Composables/useToast';
import { apiError } from '@/utils/apiError';
import { cleanOcr, findMatches, guessLanguage } from '@/utils/documentText';
import { t, tc } from '@/i18n';

const props = defineProps({
  media: { type: Object, required: true },
  reader: { type: Object, required: true },
  canEdit: { type: Boolean, default: false },
  // Pages à afficher : [{ n, url }] (pages d'un PDF, ou l'image elle-même).
  viewerPages: { type: Array, default: () => [] },
});
defineEmits(['details']);

const toast = useToast();

// Copie locale : mise à jour tout de suite après une correction, puis
// remplacée par la version du serveur au rechargement.
const paragraphs = ref([]);
const notes = ref([]);
const versions = ref({});
const reviewed = ref(null);
watch(() => props.reader, (r) => {
  paragraphs.value = r.paragraphs.map((p) => ({ ...p }));
  notes.value = [...r.notes];
  versions.value = { ...(r.versions || {}) };
  reviewed.value = r.reviewed;
}, { immediate: true });

const isOcr = computed(() => props.reader.source === 'ocr');
const isPdf = computed(() => props.media.mime_type === 'application/pdf');
const bilingual = computed(() => props.reader.bilingual);
const hasText = computed(() => paragraphs.value.length > 0);
const title = computed(() => props.media.title || props.media.original_name);
const textPages = computed(() => props.reader.pages || []);
const paged = computed(() => textPages.value.length > 0);
const originalName = computed(() => {
  const code = guessLanguage(paragraphs.value.filter((p) => p.lang === 'original').map((p) => p.text).join(' '));
  return { de: t('Allemand'), en: t('Anglais'), es: t('Espagnol'), it: t('Italien'), la: t('Latin') }[code] || t('Texte d’origine');
});
const kindLabel = computed(() => {
  const n = props.viewerPages.length;
  if (isPdf.value) return tc('PDF · :count page|PDF · :count pages', n);
  return n > 1 ? tc(':count page|:count pages', n) : t('Image');
});

// ---------- Pages ----------
const pageNumbers = computed(() => {
  if (props.viewerPages.length > 1) return props.viewerPages.map((p) => p.n);
  if (textPages.value.length > 1) return [...textPages.value].sort((a, b) => a - b);
  return [props.viewerPages[0]?.n ?? textPages.value[0] ?? 1];
});
const pageTotal = computed(() => Math.max(pageNumbers.value.length, ...pageNumbers.value));
const pageIndex = ref(0);
const currentN = computed(() => pageNumbers.value[pageIndex.value]);
const currentImage = computed(() => props.viewerPages.find((p) => p.n === currentN.value) || props.viewerPages[0] || null);
const textEl = ref(null);
const viewerEl = ref(null);
const zoom = ref(1);
const mobileViews = computed(() => [
  { key: 'text', label: t('Texte') },
  ...(currentImage.value ? [{ key: 'page', label: t('Page') }, { key: 'both', label: t('Les deux') }] : []),
]);
const mview = ref('text');

function goTo(i) {
  pageIndex.value = Math.max(0, Math.min(pageNumbers.value.length - 1, i));
  editing.value = null;
  nextTick(() => {
    textEl.value?.scrollTo?.({ top: 0 });
    viewerEl.value?.scrollTo?.({ top: 0 });
    if (window.innerWidth < 1024) textEl.value?.closest('section')?.scrollIntoView({ block: 'start' });
  });
}
const go = (d) => goTo(pageIndex.value + d);

// ---------- Langue ----------
const lang = ref(props.reader.bilingual ? 'translation' : 'original');
const intro = computed(() => paragraphs.value.filter((p) => p.page === null));
const pageParas = computed(() => (paged.value ? paragraphs.value.filter((p) => p.page === currentN.value) : paragraphs.value));
const origParas = computed(() => pageParas.value.filter((p) => p.lang === 'original'));
const transParas = computed(() => pageParas.value.filter((p) => p.lang === 'translation'));
const shownParas = computed(() => {
  if (!bilingual.value) return pageParas.value;
  const list = lang.value === 'translation' ? transParas.value : origParas.value;
  // Page sans traduction (ou sans original) : on montre ce qu'il y a.
  return list.length ? list : pageParas.value;
});
const subtitle = computed(() => {
  const parts = [];
  if (bilingual.value) {
    parts.push(lang.value === 'original' ? t('Texte d’origine') : lang.value === 'translation' ? t('Traduction française') : t(':lang et français', { lang: originalName.value }));
  }
  parts.push(isOcr.value ? t('lu automatiquement') : t('saisi à la main'));
  if (props.canEdit) parts.push(window.matchMedia?.('(pointer: fine)').matches ? t('survolez un paragraphe pour le corriger') : t('touchez un paragraphe pour le corriger'));
  return parts.join(' · ');
});

// ---------- Taille du texte ----------
const fs = ref(Number(localStorage.getItem('doc-reader-fs')) || 1);
function setFs(d) {
  fs.value = Math.round(Math.min(1.5, Math.max(0.8, fs.value + d)) * 10) / 10;
  localStorage.setItem('doc-reader-fs', String(fs.value));
}

// ---------- Recherche (sans tenir compte des accents ni des majuscules) ----------
const q = ref('');
const searching = computed(() => q.value.trim().length > 1);
const displayText = (p) => (isOcr.value ? cleanOcr(p.text) : p.text);
const hitsOf = (p) => (searching.value ? findMatches(displayText(p), q.value.trim()).length : 0);
const hitPages = computed(() => {
  if (!searching.value) return [];
  const by = new Map();
  for (const p of paragraphs.value) {
    const c = hitsOf(p);
    if (!c) continue;
    const key = p.page ?? 'intro';
    const e = by.get(key) || { key, n: p.page, count: 0, langs: new Set() };
    e.count += c;
    e.langs.add(p.lang);
    by.set(key, e);
  }
  return [...by.values()];
});
const totalHits = computed(() => hitPages.value.reduce((s, h) => s + h.count, 0) || (paged.value ? 0 : paragraphs.value.reduce((s, p) => s + hitsOf(p), 0)));
const introHits = computed(() => (searching.value ? intro.value.reduce((s, p) => s + hitsOf(p), 0) : 0));
function goToHit(h) {
  if (h.n !== null) goTo(pageNumbers.value.indexOf(h.n));
  // Résultats dans l'autre langue : on montre les deux.
  if (bilingual.value && lang.value !== 'both' && ![...h.langs].includes(lang.value)) lang.value = 'both';
  nextTick(() => textEl.value?.querySelector('mark')?.scrollIntoView({ block: 'center' }));
}
watch(q, () => {
  if (!searching.value || !paged.value) return;
  // Rien sur la page affichée : on va à la première page qui a un résultat.
  const here = hitPages.value.find((h) => h.n === currentN.value);
  if (!here && hitPages.value.length) goToHit(hitPages.value.find((h) => h.n !== null) || hitPages.value[0]);
});

// ---------- Doutes ----------
const kinds = computed(() => [
  { key: 'misread', label: t('Mot mal lu') },
  { key: 'translation', label: t('Traduction à revoir') },
  { key: 'inconsistency', label: t('Incohérence avec un autre document') },
  { key: 'other', label: t('Autre') },
]);
// Un doute retrouve son paragraphe par son numéro, ou par son début s'il a bougé.
const anchorOf = (n) => {
  if (n.paragraph === null || n.paragraph === undefined) return null;
  const p = paragraphs.value[n.paragraph];
  if (p && (!n.excerpt || p.text.startsWith(n.excerpt))) return p.i;
  const found = n.excerpt ? paragraphs.value.find((x) => x.text.startsWith(n.excerpt)) : null;
  return found ? found.i : (p ? p.i : null);
};
const notesByPara = computed(() => {
  const m = {};
  for (const n of notes.value) {
    const i = anchorOf(n);
    if (i !== null) (m[i] ||= []).push(n);
  }
  return m;
});
const looseNotes = computed(() => notes.value.filter((n) => anchorOf(n) === null));
const openNotes = computed(() => notes.value.filter((n) => !n.resolved));
const pagesWithNotes = computed(() => new Set(openNotes.value.map((n) => paragraphs.value[anchorOf(n)]?.page).filter((n) => n != null)));
function goToFirstNote() {
  const n = openNotes.value.map((x) => paragraphs.value[anchorOf(x)]).find(Boolean);
  if (n?.page != null) goTo(pageNumbers.value.indexOf(n.page));
  if (n && bilingual.value && lang.value !== 'both' && n.lang !== lang.value) lang.value = 'both';
  nextTick(() => textEl.value?.querySelector('.doc-note')?.scrollIntoView({ block: 'center', behavior: 'smooth' }));
}

const flag = ref(null);
function openFlag(i) {
  flag.value = { paragraph: i, kind: i === null ? 'other' : 'misread', body: '', excerpt: i === null ? null : displayText(paragraphs.value[i]).slice(0, 220) };
}
const busy = ref(false);
async function saveFlag() {
  busy.value = true;
  try {
    const { data } = await axios.post(`/media/${props.media.id}/text/notes`, { paragraph: flag.value.paragraph, kind: flag.value.kind, body: flag.value.body.trim() || null });
    notes.value.push(data.note);
    flag.value = null;
    toast.success(t('Doute signalé : il apparaît en marge du texte.'));
  } catch (e) {
    toast.error(apiError(e, t('Impossible d’enregistrer le doute.')));
  } finally {
    busy.value = false;
  }
}
async function resolveNote(note, resolved) {
  try {
    const { data } = await axios.patch(`/media/text-notes/${note.id}`, { resolved });
    notes.value = notes.value.map((n) => (n.id === note.id ? data.note : n));
  } catch (e) {
    toast.error(apiError(e, t('Impossible de modifier ce doute.')));
  }
}
async function removeNote(note) {
  try {
    await axios.delete(`/media/text-notes/${note.id}`);
    notes.value = notes.value.filter((n) => n.id !== note.id);
  } catch (e) {
    toast.error(apiError(e, t('Impossible de supprimer ce doute.')));
  }
}

// ---------- Corrections et versions ----------
const editing = ref(null);
const draft = ref('');
const openVersions = ref(null);
const sheet = ref(null);
// Passages dont le texte diffère de celui d'origine (une correction rétablie ne compte plus).
const correctedCount = computed(() => Object.entries(versions.value).filter(([i, list]) => {
  const live = (list || []).filter((v) => !v.reverted);
  return live.length && paragraphs.value[i] && paragraphs.value[i].text !== live[live.length - 1].before;
}).length);
function startEdit(i) {
  editing.value = i;
  // Texte lu automatiquement : on corrige directement la version recollée.
  draft.value = displayText(paragraphs.value[i]);
}
function toggleVersions(i) {
  openVersions.value = openVersions.value === i ? null : i;
}
async function saveParagraph(i, text) {
  const p = paragraphs.value[i];
  busy.value = true;
  try {
    const { data } = await axios.put(`/media/${props.media.id}/text/paragraphs/${i}`, { before: p.text, after: text });
    paragraphs.value[i] = { ...p, text: data.paragraph.text };
    if (data.change) versions.value = { ...versions.value, [i]: [data.change, ...(versions.value[i] || [])] };
    editing.value = null;
    toast.success(t('Correction enregistrée : l’ancienne version reste dans l’historique.'));
    // Le reste de la page (historique, texte complet) se met à jour sans bouger.
    router.reload({ only: ['media', 'reader', 'history'], preserveScroll: true, preserveState: true });
  } catch (e) {
    if (e.response?.status === 409 && e.response.data?.paragraph) {
      paragraphs.value[i] = { ...p, text: e.response.data.paragraph.text };
    }
    toast.error(apiError(e, t('Impossible d’enregistrer la correction.')));
  } finally {
    busy.value = false;
  }
}
async function copy(i) {
  try {
    await navigator.clipboard.writeText(displayText(paragraphs.value[i]));
    toast.success(t('Passage copié.'));
  } catch {
    toast.error(t('Impossible de copier.'));
  }
}

async function setReviewed(value) {
  busy.value = true;
  try {
    const { data } = await axios.post(`/media/${props.media.id}/text/review`, { reviewed: value });
    reviewed.value = data.reviewed;
    toast.success(value ? t('Merci ! Le texte est marqué comme relu.') : t('Le texte est de nouveau « à relire ».'));
  } catch (e) {
    toast.error(apiError(e, t('Impossible d’enregistrer.')));
  } finally {
    busy.value = false;
  }
}

// ---------- Paragraphe ----------
const paraProps = (p) => ({
  paragraph: p,
  text: displayText(p),
  query: searching.value ? q.value.trim() : '',
  doubts: isOcr.value && !reviewed.value,
  notes: notesByPara.value[p.i] || [],
  versions: versions.value[p.i] || [],
  canEdit: props.canEdit,
  editing: editing.value === p.i,
  draft: draft.value,
  showVersions: openVersions.value === p.i,
  busy: busy.value,
});
const paraEvents = {
  edit: (i) => startEdit(i),
  flag: (i) => openFlag(i),
  'toggle-versions': (i) => toggleVersions(i),
  tap: (i) => { sheet.value = i; },
  'update:draft': (v) => { draft.value = v; },
  save: (i, text) => saveParagraph(i, text),
  cancel: () => { editing.value = null; },
  restore: (i, text) => saveParagraph(i, text),
  resolve: resolveNote,
  remove: removeNote,
};
</script>

<style scoped>
.doc-reader { --read: 'Source Serif 4', 'Source Serif Pro', Georgia, 'Noto Serif', serif; }
.doc-badge {
  display: inline-flex; align-items: center; gap: 0.35rem; min-height: 1.6rem; padding: 0.1rem 0.65rem;
  border-radius: 999px; font-size: 12.5px; font-weight: 600;
  background: var(--color-white, #fff); border: 1px solid var(--color-surface-200); color: var(--color-surface-600);
}
.doc-badge--ok { background: #f0fdf4; border-color: #bbf7d0; color: #15803d; }
.doc-badge--warn { background: #fffbeb; border-color: #fcd34d; color: #b45309; }
:global([data-theme='dark']) .doc-badge--ok { background: rgb(21 128 61 / 0.15); border-color: rgb(21 128 61 / 0.4); color: #86efac; }
:global([data-theme='dark']) .doc-badge--warn { background: rgb(217 119 6 / 0.15); border-color: rgb(217 119 6 / 0.4); color: #fcd34d; }
.doc-btn {
  display: inline-flex; align-items: center; gap: 0.35rem; height: 2.25rem; padding: 0 0.9rem; border-radius: 999px;
  font-size: 13.5px; font-weight: 600; white-space: nowrap; border: 1px solid var(--color-surface-300);
  background: var(--color-white, #fff); color: var(--color-surface-800);
}
.doc-btn:hover:not(:disabled) { border-color: var(--color-surface-400); }
.doc-btn:disabled { opacity: 0.4; cursor: default; }
.doc-btn--primary { background: var(--color-brand-600); border-color: var(--color-brand-600); color: #fff; }
.doc-round {
  width: 2rem; height: 2rem; border-radius: 999px; border: 1px solid var(--color-surface-300);
  display: grid; place-items: center; background: var(--color-white, #fff);
}
.doc-round:disabled { opacity: 0.35; }
.doc-seg { display: inline-flex; background: var(--color-surface-100); border-radius: 999px; padding: 3px; }
.doc-seg button { height: 1.9rem; padding: 0 0.8rem; border-radius: 999px; font-size: 13px; font-weight: 600; color: var(--color-surface-600); }
.doc-seg button[aria-pressed='true'] { background: var(--color-white, #fff); color: var(--color-surface-900); box-shadow: 0 1px 2px rgb(0 0 0 / 0.1); }
.doc-search {
  display: flex; align-items: center; gap: 0.4rem; height: 2.15rem; padding: 0 0.75rem; border-radius: 999px;
  border: 1px solid var(--color-surface-300); background: var(--color-white, #fff); font-size: 13.5px; color: var(--color-surface-500);
}
.doc-search input { border: 0; outline: 0; background: none; padding: 0; width: 100%; font-size: 14px; color: var(--color-surface-900); box-shadow: none; }
.doc-search input:focus { box-shadow: none; }
.doc-col-title { font-size: 11.5px; font-weight: 700; letter-spacing: 0.06em; text-transform: uppercase; color: var(--color-surface-500); margin-bottom: 0.5rem; }
.doc-sheet-btn { display: block; width: 100%; text-align: left; padding: 0.9rem 1.25rem; font-size: 15px; font-weight: 600; color: var(--color-surface-800); border-bottom: 1px solid var(--color-surface-100); }

/* Corps : texte seul sur téléphone ; page | texte (et miniatures) sur ordinateur */
.doc-body { display: block; }
.doc-viewer { position: relative; background: #e7e1d6; overflow: auto; }
:global([data-theme='dark']) .doc-viewer { background: #2b2620; }
.doc-viewer img { display: block; max-width: none; margin: 0 auto; box-shadow: 0 2px 10px rgb(0 0 0 / 0.15); background: #fff; }
.doc-viewer--split { position: sticky; top: 4rem; z-index: 5; max-height: 42vh; border-bottom: 1px solid var(--color-surface-300); }
.doc-zoom { position: sticky; top: 0.6rem; float: right; height: 0; margin: 0.6rem; display: flex; flex-direction: column; gap: 0.4rem; z-index: 2; overflow: visible; }
.doc-zoom button { width: 2.1rem; height: 2.1rem; border-radius: 999px; background: rgb(255 255 255 / 0.94); color: #1c1917; box-shadow: 0 1px 4px rgb(0 0 0 / 0.2); font-weight: 700; }
.doc-zoom button:disabled { opacity: 0.4; }
.doc-text { padding: 1.25rem 1rem 2rem; }
.doc-thumbs { flex-direction: column; gap: 0.5rem; padding: 0.6rem 0.5rem; overflow: auto; background: #efe9df; border-right: 1px solid var(--color-surface-200); }
:global([data-theme='dark']) .doc-thumbs { background: #241f19; }
.doc-thumb { position: relative; display: block; flex: none; border-radius: 4px; overflow: hidden; border: 2px solid transparent; background: #fff; }
.doc-thumb img { display: block; width: 100%; height: 4.4rem; object-fit: cover; object-position: top; }
.doc-thumb span { position: absolute; bottom: 2px; right: 4px; font-size: 10px; font-weight: 700; color: #57534e; background: rgb(255 255 255 / 0.85); border-radius: 3px; padding: 0 3px; }
.doc-thumb.is-on { border-color: var(--color-brand-600); }
.doc-thumb.has-note::after { content: ''; position: absolute; top: 4px; left: 4px; width: 8px; height: 8px; border-radius: 999px; background: var(--color-brand-600); }

@media (min-width: 1024px) {
  .doc-body { display: grid; grid-template-columns: minmax(0, 46%) minmax(0, 1fr); height: clamp(560px, calc(100vh - 13rem), 1100px); }
  .doc-body--thumbs { grid-template-columns: 5rem minmax(0, 44%) minmax(0, 1fr); }
  .doc-body:not(:has(.doc-viewer)) { grid-template-columns: minmax(0, 1fr); }
  .doc-viewer { border-right: 1px solid var(--color-surface-200); }
  .doc-viewer--split { position: relative; max-height: none; border-bottom: 0; }
  .doc-text { overflow: auto; padding: 1.4rem 2.5rem 3rem 3rem; }
}
</style>
