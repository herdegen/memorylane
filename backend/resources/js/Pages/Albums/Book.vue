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

      <!-- Zone du livre : la double page tient en largeur ET en hauteur. -->
      <div class="stage absolute inset-x-2 sm:inset-x-16 inset-y-2 sm:inset-y-4 flex items-center justify-center">
      <Transition :name="direction > 0 ? 'turn-next' : 'turn-prev'" mode="out-in">
        <div :key="spreadKey" class="spread flex items-stretch justify-center" :style="{ aspectRatio: spreadRatio, width: `min(100cqw, ${spreadRatio} * 100cqh)` }">
          <div v-for="(page, side) in spread" :key="page.id" class="page relative h-full shrink-0" :class="spread.length === 2 ? (side === 0 ? 'page-left' : 'page-right') : 'page-single'" :style="{ aspectRatio: `${page.width} / ${page.height}` }">
            <img :src="page.image" :alt="page.title || $t('Page :n', { n: page.position })" class="absolute inset-0 w-full h-full object-contain" draggable="false" />
            <button
              v-for="h in page.hotspots"
              :key="h.media_id"
              type="button"
              class="hotspot absolute"
              :style="{ left: `${h.x}%`, top: `${h.y}%`, width: `${h.w}%`, height: `${h.h}%` }"
              :aria-label="mediaTitle(h.media_id) || $t('Ouvrir la photo')"
              :title="mediaTitle(h.media_id) || undefined"
              @click="openPhoto(h.media_id)"
            ></button>
          </div>
        </div>
      </Transition>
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
        @input="goToPage(Number($event.target.value))"
      />
    </footer>
  </div>
</template>

<script setup>
import { ref, computed, onMounted, onBeforeUnmount, watch } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import { usePhotoSwipe } from '@/Composables/usePhotoSwipe';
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
const direction = ref(1);

// Double page sur ordinateur : la couverture seule, puis 2-3, 4-5…
const spreadStart = (i) => (!wide.value || i === 0 ? i : i - ((i - 1) % 2));
const spread = computed(() => {
  const start = spreadStart(index.value);
  if (!wide.value || start === 0) return [props.pages[start]];
  return props.pages.slice(start, start + 2);
});
const spreadKey = computed(() => spread.value.map((p) => p.id).join('-'));
const spreadRatio = computed(() => spread.value.reduce((s, p) => s + p.width / p.height, 0));
const canPrev = computed(() => spreadStart(index.value) > 0);
const canNext = computed(() => spreadStart(index.value) + spread.value.length < props.pages.length);

const next = () => { if (canNext.value) { direction.value = 1; index.value = spreadStart(index.value) + spread.value.length; } };
const prev = () => {
  if (!canPrev.value) return;
  direction.value = -1;
  const start = spreadStart(index.value);
  index.value = wide.value ? Math.max(0, spreadStart(start - 1)) : start - 1;
};
const goToPage = (i) => { direction.value = i >= index.value ? 1 : -1; index.value = Math.max(0, Math.min(props.pages.length - 1, i)); };

// Chapitres : les pages titrées (les pages sans titre continuent le chapitre).
const chapters = computed(() => props.pages.map((p, i) => ({ index: i, title: p.title })).filter((c) => c.title));
const chapterTarget = ref(0);
const currentChapter = computed(() => {
  let title = null;
  for (const c of chapters.value) if (c.index <= spreadStart(index.value) + spread.value.length - 1) title = c.title;
  return title;
});
watch(index, () => { const c = chapters.value.filter((c) => c.index <= index.value).pop(); if (c) chapterTarget.value = c.index; });

const spreadTitles = computed(() => [...new Set(spread.value.map((p) => p.title).filter(Boolean))].join(' · '));
const pageLabel = computed(() => {
  const first = spreadStart(index.value) + 1;
  const last = first + spread.value.length - 1;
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
watch(index, (i) => history.replaceState(history.state, '', `#page-${spreadStart(i) + 1}`));
</script>

<style scoped>
.book {
  background: radial-gradient(ellipse at center, #3b2a1d 0%, #1c140e 70%);
  outline: none;
}
.stage { container-type: size; }
.page { box-shadow: 0 18px 40px rgba(0, 0, 0, 0.45); background: #e8dcc4; }
.page-left { border-radius: 6px 0 0 6px; box-shadow: -10px 18px 40px rgba(0, 0, 0, 0.45), inset -18px 0 24px -16px rgba(0, 0, 0, 0.35); }
.page-right { border-radius: 0 6px 6px 0; box-shadow: 10px 18px 40px rgba(0, 0, 0, 0.45), inset 18px 0 24px -16px rgba(0, 0, 0, 0.35); }
.page-single { border-radius: 6px; }
.hotspot {
  border-radius: 3px;
  outline: 2px solid transparent;
  transition: outline-color 0.15s, box-shadow 0.15s, background-color 0.15s;
  cursor: zoom-in;
}
.hotspot:hover, .hotspot:focus-visible {
  outline-color: rgba(245, 158, 11, 0.95);
  box-shadow: 0 0 0 4px rgba(245, 158, 11, 0.25);
  background-color: rgba(255, 255, 255, 0.06);
}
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

/* Tourner la page : léger mouvement en perspective. */
.turn-next-enter-active, .turn-next-leave-active, .turn-prev-enter-active, .turn-prev-leave-active { transition: transform 0.32s ease, opacity 0.32s ease; }
.turn-next-enter-from { transform: perspective(1600px) rotateY(-14deg) translateX(40px); opacity: 0; }
.turn-next-leave-to { transform: perspective(1600px) rotateY(14deg) translateX(-40px); opacity: 0; }
.turn-prev-enter-from { transform: perspective(1600px) rotateY(14deg) translateX(-40px); opacity: 0; }
.turn-prev-leave-to { transform: perspective(1600px) rotateY(-14deg) translateX(40px); opacity: 0; }
</style>
