<template>
  <!-- Album-livre : les pages scannées d'un album fait main, à feuilleter.
       Ordinateur : double page (la couverture seule) ; téléphone : une page,
       on glisse du doigt. Chaque photo collée est une zone qui ouvre la photo
       de l'album (visionneuse, avec retouche, personnes et date). -->
  <Head :title="album.name" />
  <div class="book fixed inset-0 flex flex-col text-[#f4ead8] select-none" @keydown="onKey" tabindex="-1" ref="root">
    <!-- Barre du haut -->
    <header class="shrink-0 flex items-center gap-3 px-3 sm:px-6 h-14">
      <Link :href="`/albums/${album.id}`" class="w-10 h-10 rounded-full grid place-items-center bg-white/10 hover:bg-white/20" :aria-label="$t('Retour à l’album')">
        <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24" aria-hidden="true"><path d="M15 19l-7-7 7-7" /></svg>
      </Link>
      <div class="min-w-0 flex-1">
        <h1 class="font-display text-base sm:text-lg font-semibold truncate">{{ album.name }}</h1>
        <p class="text-xs text-[#f4ead8]/60 truncate">{{ currentChapter || $t('Feuilleter l’album') }}</p>
      </div>
      <select v-model.number="chapterTarget" class="hidden sm:block max-w-[16rem] h-10 rounded-full bg-white/10 border-0 text-sm text-[#f4ead8] pl-4 pr-8" :aria-label="$t('Aller au chapitre')" @change="goToPage(chapterTarget)">
        <option v-for="c in chapters" :key="c.index" :value="c.index" class="text-ink">{{ c.title }}</option>
      </select>
      <a v-if="pdfUrl" :href="pdfUrl" target="_blank" rel="noopener" class="hidden sm:inline-flex h-10 items-center px-4 rounded-full bg-white/10 hover:bg-white/20 text-sm font-semibold">{{ $t('PDF d’origine') }}</a>
    </header>

    <!-- Le livre -->
    <main class="flex-1 min-h-0 relative" @touchstart.passive="onTouchStart" @touchend="onTouchEnd">
      <button type="button" class="nav left-1 sm:left-4" :disabled="!canPrev" :aria-label="$t('Page précédente')" @click="prev">
        <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24" aria-hidden="true"><path d="M15 19l-7-7 7-7" /></svg>
      </button>

      <!-- Zone du livre : le livre tient en largeur ET en hauteur. -->
      <div class="stage absolute inset-x-2 sm:inset-x-16 inset-y-2 sm:inset-y-4 flex items-center justify-center">
        <div class="book3d relative" :class="{ 'pointer-events-none': flip }" :style="{ aspectRatio: bookRatio, width: `min(100cqw, ${bookRatio} * 100cqh)` }">
          <!-- Pages posées (pendant qu'une page tourne : ce qu'il y a dessous) -->
          <template v-if="wide">
            <BookPage class="absolute inset-y-0 left-0 w-1/2" :page="base.left" side="left" :title-of="mediaTitle" @open="openPhoto" />
            <BookPage class="absolute inset-y-0 right-0 w-1/2" :page="base.right" side="right" :title-of="mediaTitle" @open="openPhoto" />
          </template>
          <BookPage v-else class="absolute inset-0" :page="base.single" side="single" :title-of="mediaTitle" @open="openPhoto" />

          <!-- La feuille qui tourne autour du dos du livre : recto = la page
               qu'on quitte, verso = la page qui arrive en face. -->
          <div v-if="flip" class="leaf" :class="`leaf-${flip.kind}`" @animationend.self="endTurn">
            <div class="face">
              <BookPage class="absolute inset-0" :page="flip.front" :side="flip.frontSide" :interactive="false" />
              <div class="shade" :class="flip.kind === 'in' ? 'shade-in' : 'shade-out'"></div>
            </div>
            <div class="face face-back">
              <BookPage v-if="flip.back" class="absolute inset-0" :page="flip.back" :side="flip.backSide" :interactive="false" />
              <div v-else class="paper-back absolute inset-0"></div>
              <div class="shade" :class="flip.kind === 'in' ? 'shade-out' : 'shade-in'"></div>
            </div>
          </div>
        </div>
      </div>

      <button type="button" class="nav right-1 sm:right-4" :disabled="!canNext" :aria-label="$t('Page suivante')" @click="next">
        <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24" aria-hidden="true"><path d="M9 5l7 7-7 7" /></svg>
      </button>
    </main>

    <!-- Bas : légende de la double page, avancement -->
    <footer class="shrink-0 px-4 sm:px-8 pb-4 pt-1 text-center">
      <p v-if="spreadTitles" class="font-display text-lg sm:text-xl">{{ spreadTitles }}</p>
      <p v-for="p in spread.filter((p) => p.caption)" :key="p.id" class="mt-1 text-sm text-[#f4ead8]/75 max-w-3xl mx-auto whitespace-pre-line">{{ p.caption }}</p>
      <p class="mt-1 text-xs text-[#f4ead8]/50">
        {{ pageLabel }} · {{ $t('Touchez une photo pour l’ouvrir') }}
      </p>
      <input
        type="range"
        min="0"
        :max="pages.length - 1"
        :value="index"
        class="mt-2 w-full max-w-xl accent-amber-500"
        :aria-label="$t('Aller à la page')"
        @input="goToPage(Number($event.target.value), false)"
      />
    </footer>
  </div>
</template>

<script setup>
import { ref, computed, onMounted, onBeforeUnmount, watch } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import { usePhotoSwipe } from '@/Composables/usePhotoSwipe';
import BookPage from '@/Components/BookPage.vue';
import { t } from '@/i18n';

const props = defineProps({
  album: { type: Object, required: true },
  pages: { type: Array, required: true },
  media: { type: Array, default: () => [] },
  pdfUrl: { type: String, default: null },
});

const root = ref(null);
const wide = ref(typeof window !== 'undefined' && window.innerWidth >= 1024);
const onResize = () => { wide.value = window.innerWidth >= 1024; };

// Index de la première page visible (0 = couverture).
const index = ref(0);
const P = props.pages;

// Double page sur ordinateur : la couverture seule à droite (comme un vrai
// livre fermé qu'on ouvre), puis 2-3, 4-5… ; téléphone : une page à la fois.
const spreadStart = (i) => (!wide.value || i === 0 ? i : i - ((i - 1) % 2));
const leftOf = (s) => (s === 0 ? null : P[s] ?? null);
const rightOf = (s) => (s === 0 ? P[0] : P[s + 1] ?? null);
const nextStart = (s) => (wide.value ? (s === 0 ? 1 : s + 2) : s + 1);
const prevStart = (s) => (wide.value ? Math.max(0, s - 2) : s - 1);
const start = computed(() => spreadStart(index.value));
const spread = computed(() => (wide.value ? [leftOf(start.value), rightOf(start.value)] : [P[start.value]]).filter(Boolean));
const spreadKey = computed(() => spread.value.map((p) => p.id).join('-'));
const canPrev = computed(() => start.value > 0);
const canNext = computed(() => nextStart(start.value) < P.length);

// Proportions d'une page : la médiane (les scans diffèrent un peu).
const pageRatio = (() => {
  const r = P.map((p) => p.width / p.height).sort((a, b) => a - b);
  return r[Math.floor(r.length / 2)] || 0.75;
})();
const bookRatio = computed(() => (wide.value ? 2 * pageRatio : pageRatio));

// Tourner la page : une feuille pivote autour du dos (CSS 3D).
const flip = ref(null);
const reducedMotion = typeof window !== 'undefined' && window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
const base = computed(() => {
  if (flip.value) return flip.value.base;
  return wide.value ? { left: leftOf(start.value), right: rightOf(start.value) } : { single: P[start.value] };
});
const turnTo = (target, animate = true) => {
  const s = start.value;
  const to = spreadStart(Math.max(0, Math.min(P.length - 1, target)));
  if (to === s || flip.value) return;
  if (!animate || reducedMotion) { index.value = to; return; }
  const fwd = to > s;
  if (wide.value) {
    flip.value = fwd
      ? { kind: 'fwd', target: to, base: { left: leftOf(s), right: rightOf(to) }, front: rightOf(s), frontSide: 'right', back: leftOf(to), backSide: 'left' }
      : { kind: 'back', target: to, base: { left: leftOf(to), right: rightOf(s) }, front: leftOf(s), frontSide: 'left', back: rightOf(to), backSide: 'right' };
  } else {
    // Téléphone : la page part vers la gauche, ou la précédente revient.
    flip.value = fwd
      ? { kind: 'fwd-single', target: to, base: { single: P[to] }, front: P[s], frontSide: 'single', back: null }
      : { kind: 'in', target: to, base: { single: P[s] }, front: P[to], frontSide: 'single', back: null };
  }
  // Filet de sécurité si la fin d'animation n'arrive pas (onglet en arrière-plan).
  const current = flip.value;
  setTimeout(() => { if (flip.value === current) endTurn(); }, 1300);
};
const endTurn = () => { if (flip.value) { index.value = flip.value.target; flip.value = null; } };
const next = () => { if (canNext.value) turnTo(nextStart(start.value)); };
const prev = () => { if (canPrev.value) turnTo(prevStart(start.value)); };
const goToPage = (i, animate = true) => turnTo(i, animate);

// Les pages voisines se chargent d'avance (sinon la feuille tourne à vide).
const preloaded = new Set();
watch(start, (s) => {
  for (let i = Math.max(0, s - 2); i <= Math.min(P.length - 1, s + 4); i++) {
    if (!preloaded.has(i)) { preloaded.add(i); new Image().src = P[i].image; }
  }
}, { immediate: true });

// Chapitres : les pages titrées (les pages sans titre continuent le chapitre).
const chapters = computed(() => props.pages.map((p, i) => ({ index: i, title: p.title })).filter((c) => c.title));
const chapterTarget = ref(0);
const currentChapter = computed(() => {
  let title = null;
  const last = Math.max(...spread.value.map((p) => p.position - 1));
  for (const c of chapters.value) if (c.index <= last) title = c.title;
  return title;
});
watch(index, () => { const c = chapters.value.filter((c) => c.index <= index.value).pop(); if (c) chapterTarget.value = c.index; });

const spreadTitles = computed(() => [...new Set(spread.value.map((p) => p.title).filter(Boolean))].join(' · '));
const pageLabel = computed(() => {
  const first = spread.value[0].position;
  const last = spread.value[spread.value.length - 1].position;
  return first === last ? t('Page :n sur :total', { n: first, total: props.pages.length }) : t('Pages :a-:b sur :total', { a: first, b: last, total: props.pages.length });
});

// Visionneuse : les photos de la double page, celle touchée en premier.
const mediaById = computed(() => Object.fromEntries(props.media.map((m) => [m.id, m])));
const mediaTitle = (id) => mediaById.value[id]?.title || null;
const spreadMedia = computed(() => spread.value.flatMap((p) => p.hotspots.map((h) => mediaById.value[h.media_id]).filter(Boolean)));
const { open } = usePhotoSwipe(() => spreadMedia.value, { watchSource: () => spreadKey.value, detailLink: true });
const openPhoto = (id) => { const m = mediaById.value[id]; if (m) open(m); };

// Clavier et glisser du doigt.
const onKey = (e) => {
  if (e.key === 'ArrowRight' || e.key === 'PageDown') next();
  if (e.key === 'ArrowLeft' || e.key === 'PageUp') prev();
};
let touchX = null;
const onTouchStart = (e) => { touchX = e.touches[0]?.clientX ?? null; };
const onTouchEnd = (e) => {
  if (touchX === null) return;
  const dx = (e.changedTouches[0]?.clientX ?? touchX) - touchX;
  touchX = null;
  if (dx < -50) next();
  if (dx > 50) prev();
};
const onWindowKey = (e) => { if (!document.querySelector('.pswp--open')) onKey(e); };

onMounted(() => {
  window.addEventListener('resize', onResize);
  window.addEventListener('keydown', onWindowKey);
  // Lien vers une page : /albums/{id}/livre#page-12
  const m = window.location.hash.match(/page-(\d+)/);
  if (m) index.value = Math.max(0, Math.min(props.pages.length - 1, Number(m[1]) - 1));
});
onBeforeUnmount(() => {
  window.removeEventListener('resize', onResize);
  window.removeEventListener('keydown', onWindowKey);
});
watch(index, () => history.replaceState(history.state, '', `#page-${spread.value[0].position}`));
</script>

<style scoped>
.book {
  background: radial-gradient(ellipse at center, #3b2a1d 0%, #1c140e 70%);
  outline: none;
}
.stage { container-type: size; overflow: hidden; }
.book3d { perspective: 2600px; }
.nav {
  position: absolute;
  top: 50%;
  transform: translateY(-50%);
  z-index: 10;
  width: 2.75rem;
  height: 2.75rem;
  border-radius: 999px;
  display: grid;
  place-items: center;
  background: rgba(255, 255, 255, 0.12);
}
.nav:hover:not(:disabled) { background: rgba(255, 255, 255, 0.22); }
.nav:disabled { opacity: 0.2; }

/* La feuille qui tourne. */
.leaf { position: absolute; top: 0; bottom: 0; z-index: 5; transform-style: preserve-3d; animation-duration: 0.8s; animation-timing-function: cubic-bezier(0.55, 0.05, 0.3, 1); animation-fill-mode: both; }
.leaf-fwd { left: 50%; width: 50%; transform-origin: left center; animation-name: turn-fwd; }
.leaf-back { left: 0; width: 50%; transform-origin: right center; animation-name: turn-back; }
.leaf-fwd-single { inset: 0; transform-origin: left center; animation-name: turn-fwd; }
.leaf-in { inset: 0; transform-origin: left center; animation-name: turn-in; }
.face { position: absolute; inset: 0; backface-visibility: hidden; -webkit-backface-visibility: hidden; }
.face-back { transform: rotateY(180deg); }
.paper-back { background: #e3d5ba; border-radius: 6px; box-shadow: inset 0 0 40px rgba(0, 0, 0, 0.25); }
.shade { position: absolute; inset: 0; pointer-events: none; background: linear-gradient(90deg, rgba(0, 0, 0, 0.5), rgba(0, 0, 0, 0.15)); animation-duration: 0.8s; animation-fill-mode: both; animation-timing-function: linear; }
.shade-out { animation-name: shade-out; }
.shade-in { animation-name: shade-in; }
@keyframes turn-fwd { from { transform: rotateY(0deg); } to { transform: rotateY(-180deg); } }
@keyframes turn-back { from { transform: rotateY(0deg); } to { transform: rotateY(180deg); } }
@keyframes turn-in { from { transform: rotateY(-180deg); } to { transform: rotateY(0deg); } }
@keyframes shade-out { 0% { opacity: 0; } 50%, 100% { opacity: 0.6; } }
@keyframes shade-in { 0%, 50% { opacity: 0.6; } 100% { opacity: 0; } }
</style>
