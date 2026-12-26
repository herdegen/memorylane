<template>
  <Head :title="story.title" />
  <AppLayout>
    <!-- Où j'en suis : barre fine et chapitre du moment, sous le menu. -->
    <div v-if="reading" class="fixed inset-x-0 top-16 z-30 bg-page/95 backdrop-blur-sm border-b border-surface-200">
      <div class="max-w-3xl mx-auto h-11 pl-4 pr-2 sm:px-6 flex items-center gap-1">
        <button type="button" class="flex-1 min-w-0 h-11 flex items-center gap-2 text-left" :aria-label="$t('Chapitres')" @click="sheet = 'chapters'">
          <span v-if="story.chapters.length > 1" class="shrink-0 text-xs font-semibold text-surface-500 tabular-nums">{{ current + 1 }}/{{ story.chapters.length }}</span>
          <span class="truncate text-sm font-semibold text-surface-900">{{ tr.text(story.chapters[current]?.title) }}</span>
          <svg class="w-4 h-4 shrink-0 text-surface-500" fill="none" stroke="currentColor" stroke-width="2.4" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M6 9l6 6 6-6" /></svg>
        </button>
        <button type="button" class="w-11 h-11 shrink-0 flex items-center justify-center rounded-full text-surface-700 hover:bg-surface-100" :aria-label="$t('Taille du texte')" :title="$t('Taille du texte')" @click="nextSize">
          <span class="font-display text-sm font-bold" aria-hidden="true">A</span><span class="font-display text-xl font-bold leading-none" aria-hidden="true">A</span>
        </button>
      </div>
      <div class="h-0.5 bg-action origin-left" :style="{ transform: `scaleX(${progress})` }" aria-hidden="true"></div>
    </div>

    <!-- Couverture : l'image de l'histoire, le titre par-dessus. -->
    <header class="relative overflow-hidden" :class="cover ? 'bg-ink' : ''">
      <img v-if="cover" :src="cover.url" alt="" class="absolute inset-0 w-full h-full object-cover" :class="cover.text ? 'object-top opacity-20 blur-[2px] scale-105' : 'object-[50%_25%] opacity-70'" />
      <div v-if="cover" class="absolute inset-0 bg-linear-to-t from-black/90 via-black/55 to-black/35"></div>
      <div class="relative max-w-3xl mx-auto px-4 sm:px-6 pt-3 sm:pt-8 pb-5 sm:pb-9 flex flex-col" :class="cover ? 'min-h-[210px] sm:min-h-[320px]' : ''">
        <div class="flex items-center justify-between gap-3 text-sm">
          <Link href="/stories" class="h-10 inline-flex items-center gap-1.5 rounded-full font-semibold" :class="cover ? 'px-3.5 -ml-1 bg-black/45 text-snow hover:bg-black/60' : 'text-surface-600 hover:text-brand-700'">
            <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.4" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M15 19l-7-7 7-7" /></svg>{{ $t('Histoires') }}
          </Link>
          <div v-if="canEdit" class="flex items-center gap-2">
            <span v-if="!story.published" class="px-2.5 py-1 rounded-chip bg-surface-100 text-surface-700 text-xs font-semibold">{{ $t('Brouillon') }}</span>
            <Link :href="`/stories/${story.id}/history`" class="w-10 h-10 inline-flex items-center justify-center rounded-full" :class="cover ? 'bg-black/45 text-snow hover:bg-black/60' : 'text-surface-600 hover:bg-surface-100'" :aria-label="$t('Historique des versions')" :title="$t('Historique des versions')">
              <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24" aria-hidden="true"><path d="M3.5 12a8.5 8.5 0 108.5-8.5A9 9 0 005 6.5M3.5 3v4h4M12 7.5V12l3 2" /></svg>
            </Link>
            <Link :href="`/stories/${story.id}/edit`" class="h-10 px-4 inline-flex items-center rounded-chip font-semibold" :class="cover ? 'bg-snow/95 text-ink hover:bg-snow' : 'border border-surface-300 text-surface-800 hover:bg-surface-100'">{{ $t('Modifier') }}</Link>
          </div>
        </div>

        <div class="mt-auto pt-6 sm:pt-10 flex flex-col gap-1.5 sm:gap-3" :class="cover ? 'text-snow' : 'text-surface-900'">
          <p class="flex flex-wrap items-center gap-x-3 gap-y-1 text-sm" :class="cover ? 'text-snow/85' : 'text-surface-600'">
            <span class="font-semibold">{{ kindLabel(story.kind) }}</span>
            <span v-if="story.period">{{ story.period }}</span>
          </p>
          <h1 class="font-display text-[28px] leading-[1.15] sm:text-5xl font-bold text-balance">{{ tr.text(story.title) }}</h1>
          <p class="text-sm" :class="cover ? 'text-snow/85' : 'text-surface-600'">{{ $tc(':count min de lecture|:count min de lecture', story.reading_minutes) }}<template v-if="story.documents_count"> · {{ $tc(':count document|:count documents', story.documents_count) }}</template></p>
        </div>
      </div>
    </header>

    <article ref="article" class="max-w-3xl mx-auto px-4 sm:px-6 pt-6 pb-16" :style="{ '--read': `${SIZES[size]}px` }">
      <div class="flex flex-col gap-5">
        <TranslateButton :tr="tr" />
        <p v-if="story.summary" class="text-lg sm:text-xl leading-relaxed text-surface-900 font-medium whitespace-pre-line">{{ tr.text(story.summary) }}</p>

        <!-- Personnes : une ligne, la liste complète sur demande. -->
        <button v-if="story.people.length" type="button" class="w-full sm:w-auto sm:self-start min-h-14 flex items-center gap-3 rounded-2xl bg-white border border-surface-200 px-3 py-2 text-left hover:border-brand-400 transition" @click="sheet = 'people'">
          <span class="flex shrink-0 -space-x-2.5">
            <PersonAvatar v-for="p in story.people.slice(0, 3)" :key="p.id" :person="p" :size="9" class="ring-2 ring-white dark:ring-surface-100" />
          </span>
          <span class="flex-1 min-w-0 text-sm leading-snug">
            <span class="block font-semibold text-surface-900 truncate">{{ mainPerson.name }}</span>
            <span class="block text-surface-600 truncate">{{ [mainPerson.relation, others && $tc('et :count autre personne|et :count autres personnes', others)].filter(Boolean).join(' · ') }}</span>
          </span>
          <span class="shrink-0 text-surface-500" aria-hidden="true">›</span>
        </button>

        <!-- Le fil : par qui le personnage principal est de ma famille -->
        <KinshipLine v-if="story.kinship_line" :line="story.kinship_line" />

        <!-- Histoire sensible -->
        <p v-if="story.sensitive" class="rounded-xl bg-amber-50 text-amber-900 border border-amber-200 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-200 px-4 py-3 text-sm">
          {{ $t('Cette histoire évoque des faits douloureux. Elle est racontée avec les documents de l’époque.') }}
        </p>

        <button v-if="resumeAt" type="button" class="self-start min-h-11 rounded-chip bg-action text-white px-5 text-sm font-semibold max-w-full truncate" @click="goTo(resumeAt)">
          {{ $t('Reprendre : :chapter', { chapter: tr.text(story.chapters[resumeAt].title) }) }}
        </button>
      </div>

      <!-- Chapitres -->
      <section v-for="(c, n) in story.chapters" :id="`ch-${c.id}`" :key="c.id" data-chapter class="flex flex-col gap-5 scroll-mt-28" :class="n ? 'mt-12 pt-10 border-t border-surface-200' : 'pt-10'">
        <span v-if="c.when_label" class="text-sm font-semibold text-brand-600">{{ tr.text(c.when_label) }}</span>
        <h2 class="font-display text-2xl sm:text-3xl font-bold text-surface-900 text-balance">{{ tr.text(c.title) }}</h2>
        <template v-for="(b, i) in c.blocks" :key="i">
          <p v-if="b.type === 'text'" class="ml-read text-surface-800 whitespace-pre-line" :class="{ 'ml-dropcap': n === 0 && i === firstText }">{{ tr.text(b.text) }}</p>
          <blockquote v-else-if="b.type === 'quote'" class="border-l-[3px] border-brand-500 pl-4 py-1">
            <p class="font-display italic text-xl leading-snug text-surface-900 whitespace-pre-line">{{ tr.text(b.text) }}</p>
            <cite v-if="b.cite" class="block mt-1.5 not-italic text-sm text-surface-500">{{ tr.text(b.cite) }}</cite>
          </blockquote>
          <figure v-else-if="b.type === 'media' && b.media" class="-mx-4 sm:mx-0 sm:rounded-2xl bg-surface-100 py-3 sm:p-3 flex flex-col gap-2">
            <!-- Visionneuse : on passe d'un document de l'histoire au suivant
                 sans revenir à la lecture (le « i » ouvre la fiche). -->
            <a :href="`/media/${b.media.id}`" class="block cursor-zoom-in" @click.prevent="openMedia(b.media)">
              <img :src="b.media.url" :alt="b.caption || b.media.title || ''" class="mx-auto max-h-[70vh] sm:max-h-[520px] w-auto sm:rounded-md" loading="lazy" />
            </a>
            <figcaption class="px-4 sm:px-0 flex flex-wrap justify-between gap-x-3 gap-y-1 text-sm text-surface-500">
              <span class="font-semibold text-surface-800">{{ tr.text(b.caption || b.media.title) }}</span>
              <button v-if="b.media.transcription" type="button" class="min-h-9 font-semibold text-brand-700 dark:text-brand-300 hover:underline" @click="toggle(b.media.id)">
                {{ openTranscripts[b.media.id] ? $t('Masquer la transcription') : $t('Lire la transcription') }}
              </button>
            </figcaption>
            <div v-if="openTranscripts[b.media.id]" class="mx-3 sm:mx-0 rounded-xl bg-white px-4 py-3 text-[15px] leading-relaxed text-surface-800 whitespace-pre-line max-h-[60vh] overflow-y-auto">{{ tr.text(b.media.transcription) }}</div>
          </figure>
        </template>
      </section>

      <!-- Désaccords et questions -->
      <section v-if="hasDoubts" id="doutes" class="pt-10 flex flex-col gap-4 scroll-mt-20">
        <div v-if="story.disagreements.length" class="rounded-2xl bg-orange-50 dark:bg-orange-950/40 px-5 py-4">
          <h3 class="font-semibold text-orange-800 dark:text-orange-300">{{ $t('Les sources ne sont pas d’accord') }}</h3>
          <ul class="mt-2 list-disc pl-5 flex flex-col gap-1.5 text-[15px] text-surface-800">
            <li v-for="(d, i) in story.disagreements" :key="i">{{ tr.text(d) }}</li>
          </ul>
        </div>
        <div v-if="story.questions.length" class="rounded-2xl bg-sky-50 dark:bg-sky-950/40 px-5 py-4">
          <h3 class="font-semibold text-sky-800 dark:text-sky-300">{{ $t('Ce qu’on ignore encore') }}</h3>
          <div v-for="q in story.questions" :key="q.id" class="py-3 border-t border-sky-100 dark:border-sky-900 first-of-type:border-0 flex flex-col gap-2">
            <div class="flex flex-wrap items-center justify-between gap-3">
              <span class="flex-1 min-w-[14rem] text-[15px] text-surface-800">{{ tr.text(q.text) }}</span>
              <button v-if="story.published && answering !== q.id" type="button" class="shrink-0 rounded-chip border border-sky-700 dark:border-sky-300 text-sky-800 dark:text-sky-300 bg-white px-3 py-1 text-[13px] font-semibold" @click="openAnswer(q.id)">
                {{ $t('Je sais quelque chose') }}
              </button>
            </div>
            <StoryNoteList :notes="q.notes" @deleted="reload" />
            <StoryNoteForm v-if="answering === q.id" :story-id="story.id" :question-id="q.id" @done="answering = null" />
          </div>
        </div>
      </section>

      <!-- Ajouts de la famille -->
      <section class="pt-10 flex flex-col gap-3">
        <h3 v-if="story.notes.length" class="font-display text-xl font-bold text-surface-900">{{ $t('Ce que la famille ajoute') }}</h3>
        <StoryNoteList :notes="story.notes" @deleted="reload" />
        <StoryNoteForm v-if="answering === 'free'" :story-id="story.id" @done="answering = null" />
        <div class="flex flex-wrap gap-2 pt-2">
          <button v-if="story.published && answering !== 'free'" type="button" class="btn-primary" @click="openAnswer('free')">{{ $t('Ajouter ce que je sais') }}</button>
          <Link v-if="story.album" :href="`/albums/${story.album.id}`" class="btn-secondary">{{ $t('Voir l’album') }}</Link>
        </div>
      </section>

      <p class="pt-10 text-sm text-surface-600">
        {{ $t('Raconté par :name', { name: story.author || '' }) }}<template v-if="story.credits">. {{ tr.text(story.credits) }}</template>
      </p>
      <!-- Arrivé ici : l'histoire est lue (marqueur sur la page Histoires). -->
      <div ref="endMark" aria-hidden="true" class="h-px"></div>

      <div class="mt-8"><PushPromptCard context="story" /></div>

      <!-- Et après ? Une autre histoire, plutôt qu'un cul-de-sac. -->
      <Link v-if="next" :href="`/stories/${next.id}`" class="group mt-10 relative block overflow-hidden rounded-2xl bg-ink min-h-52">
        <img v-if="next.cover" :src="next.cover" alt="" class="absolute inset-0 w-full h-full object-cover object-top opacity-55 transition-transform duration-500 group-hover:scale-105" loading="lazy" />
        <span class="absolute inset-0 bg-linear-to-t from-black/90 to-black/25"></span>
        <span class="relative min-h-52 p-5 flex flex-col justify-end gap-1 text-snow">
          <span class="text-sm font-semibold text-snow/85">{{ next.read ? $t('Une autre histoire') : $t('À lire ensuite') }}</span>
          <span class="font-display text-2xl font-bold leading-tight">{{ next.title }}</span>
          <span class="text-sm text-snow/85">{{ [next.period, $tc(':count min de lecture|:count min de lecture', next.minutes)].filter(Boolean).join(' · ') }}</span>
        </span>
      </Link>
    </article>

    <BottomSheet :open="sheet === 'people'" :title="$t('Les personnes')" @close="sheet = null">
      <ul class="-mx-1 divide-y divide-surface-200">
        <li v-for="p in story.people" :key="p.id">
          <Link :href="`/people/${p.id}`" class="flex items-center gap-3 px-1 py-2.5 min-h-14">
            <PersonAvatar :person="p" :size="10" />
            <span class="min-w-0 flex-1">
              <span class="block text-[15px] font-semibold text-surface-900">{{ p.name }}<span v-if="p.years" class="font-normal text-surface-500"> · {{ p.years }}</span></span>
              <span v-if="p.role || p.relation" class="block text-sm text-surface-600">{{ [tr.text(p.role), p.relation].filter(Boolean).join(' · ') }}</span>
            </span>
            <span class="text-surface-400" aria-hidden="true">›</span>
          </Link>
        </li>
      </ul>
    </BottomSheet>
    <BottomSheet :open="sheet === 'chapters'" :title="$t('Chapitres')" @close="sheet = null">
      <ol class="flex flex-col gap-1">
        <li v-for="(c, n) in story.chapters" :key="c.id">
          <button type="button" class="w-full min-h-13 flex items-baseline gap-3 rounded-xl px-3 py-2.5 text-left" :class="n === current ? 'bg-brand-100 dark:bg-brand-500/15' : 'hover:bg-surface-100'" :aria-current="n === current ? 'true' : undefined" @click="goTo(n)">
            <span class="w-5 shrink-0 text-sm font-semibold text-surface-500 tabular-nums">{{ n + 1 }}</span>
            <span class="min-w-0"><span class="block text-[15px] font-semibold text-surface-900">{{ tr.text(c.title) }}</span><span v-if="c.when_label" class="block text-sm text-surface-600">{{ tr.text(c.when_label) }}</span></span>
          </button>
        </li>
        <li v-if="hasDoubts"><button type="button" class="w-full min-h-13 rounded-xl px-3 pl-11 text-left text-[15px] font-semibold text-surface-900 hover:bg-surface-100" @click="goTo('doutes')">{{ $t('Ce qu’on ignore') }}</button></li>
      </ol>
    </BottomSheet>
  </AppLayout>
</template>

<script setup>
import { computed, reactive, ref, onMounted, onBeforeUnmount } from 'vue';
import axios from 'axios';
import { Head, Link, router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import BottomSheet from '@/Components/BottomSheet.vue';
import PushPromptCard from '@/Components/PushPromptCard.vue';
import KinshipLine from '@/Components/KinshipLine.vue';
import PersonAvatar from '@/Components/PersonAvatar.vue';
import StoryNoteForm from '@/Components/Stories/StoryNoteForm.vue';
import StoryNoteList from '@/Components/Stories/StoryNoteList.vue';
import { storyKindLabel as kindLabel } from '@/utils/stories';
import TranslateButton from '@/Components/TranslateButton.vue';
import { useContentTranslation } from '@/Composables/useContentTranslation';
import { usePhotoSwipe } from '@/Composables/usePhotoSwipe';

const props = defineProps({
  story: { type: Object, required: true },
  canEdit: { type: Boolean, default: false },
  next: { type: Object, default: null },
});

// Traduction automatique (bouton « Traduire en … »).
const tr = useContentTranslation(() => `/stories/${props.story.id}/translation`, { source: () => [props.story.title, props.story.summary], always: true });

const openTranscripts = reactive({});
const toggle = (id) => { openTranscripts[id] = !openTranscripts[id]; };
const answering = ref(null);
const openAnswer = (id) => { answering.value = id; };
const reload = () => router.reload({ only: ['story'] });

// Médias de l'histoire, dans l'ordre de lecture (une fois chacun) : la
// visionneuse les enchaîne. Un document s'y montre par son aperçu (page 1 d'un
// PDF) ; sans aperçu (ou vidéo), le clic ouvre sa fiche comme avant.
const storyMedia = computed(() => {
  const seen = new Set();
  const list = [];
  for (const c of props.story.chapters) {
    for (const b of c.blocks || []) {
      const m = b.type === 'media' ? b.media : null;
      if (!m || seen.has(m.id)) continue;
      seen.add(m.id);
      const viewable = (m.type === 'photo' || m.type === 'document') && m.preview && m.width && m.height;
      list.push({ ...m, type: viewable ? 'photo' : m.type, title: tr.text(b.caption || m.title) || '' });
    }
  }
  return list;
});
const { open: openLightbox } = usePhotoSwipe(() => storyMedia.value, {
  watchSource: () => storyMedia.value,
  detailLink: true,
});
const openMedia = (media) => {
  if (!openLightbox(media)) router.visit(`/media/${media.id}`);
};
const hasDoubts = computed(() => props.story.disagreements.length > 0 || props.story.questions.length > 0);

// ---- Lue jusqu'en bas ---------------------------------------------------------
const endMark = ref(null);
let observer = null;
onMounted(() => {
  if (!props.story.published || !('IntersectionObserver' in window) || !endMark.value) return;
  observer = new IntersectionObserver((entries) => {
    if (!entries.some((e) => e.isIntersecting)) return;
    observer?.disconnect();
    observer = null;
    axios.post(`/stories/${props.story.id}/read`).catch(() => {});
  });
  observer.observe(endMark.value);
});
onBeforeUnmount(() => observer?.disconnect());

// ---- Confort de lecture ---------------------------------------------------------
const sheet = ref(null); // 'people' | 'chapters'
const mainPerson = computed(() => props.story.people.find((p) => p.is_main) || props.story.people[0]);
const others = computed(() => props.story.people.length - 1);
// Une vraie image de préférence ; une page de texte (elle a une transcription)
// n'est qu'une matière discrète : du texte sur du texte ne se lit pas.
const cover = computed(() => {
  // L'image choisie pour le livre d'abord.
  if (props.story.cover?.media_id && props.story.cover.url) return { url: props.story.cover.url, text: false };
  const usable = storyMedia.value.filter((m) => m.preview);
  const m = usable.find((x) => !x.transcription) || usable[0];
  return m ? { url: m.url, text: !!m.transcription } : null;
});
const firstText = computed(() => (props.story.chapters[0]?.blocks || []).findIndex((b) => b.type === 'text'));

// Préférences de cet appareil (taille, chapitre en cours) : sans effet si le
// stockage est indisponible.
const store = {
  get: (k) => { try { return localStorage.getItem(k); } catch { return null; } },
  set: (k, v) => { try { v === null ? localStorage.removeItem(k) : localStorage.setItem(k, v); } catch { /* navigation privée */ } },
};
const SIZES = [17, 19, 22];
const SIZE_KEY = 'ml-story-size';
const PLACE_KEY = `ml-story-${props.story.id}`;
const size = ref(Math.min(SIZES.length - 1, Math.max(0, Number(store.get(SIZE_KEY)) || 0)));
const nextSize = () => { size.value = (size.value + 1) % SIZES.length; store.set(SIZE_KEY, String(size.value)); };

const article = ref(null);
const reading = ref(false);
const progress = ref(0);
const current = ref(0);
const saved = Number(store.get(PLACE_KEY)) || 0;
const resumeAt = ref(saved > 0 && saved < props.story.chapters.length ? saved : null);

let frame = 0;
let lastY = 0;
function measure() {
  frame = 0;
  if (!article.value || document.body.style.overflow === 'hidden') return; // fenêtre ouverte
  const y = window.scrollY;
  const chapters = [...article.value.querySelectorAll('[data-chapter]')];
  if (!chapters.length) return;
  const top = (el) => el.getBoundingClientRect().top + y;
  const start = top(chapters[0]) - 120;
  const end = (endMark.value ? top(endMark.value) : document.documentElement.scrollHeight) - window.innerHeight;
  reading.value = y > start;
  progress.value = Math.min(1, Math.max(0, (y - start) / Math.max(1, end - start)));
  let n = 0;
  chapters.forEach((el, i) => { if (top(el) - 160 <= y) n = i; });
  current.value = n;
  // On retient le chapitre ; histoire finie : on repartira du début.
  if (reading.value) store.set(PLACE_KEY, progress.value >= 0.98 ? null : String(n));
  // En descendant, la barre d'onglets s'efface ; elle revient dès qu'on remonte.
  if (Math.abs(y - lastY) > 8) {
    const hide = reading.value && y > lastY && progress.value < 1;
    document.documentElement.toggleAttribute('data-reading', hide);
    lastY = y;
  }
}
const onScroll = () => { if (!frame) frame = requestAnimationFrame(measure); };
function goTo(target) {
  sheet.value = null;
  resumeAt.value = null;
  const id = target === 'doutes' ? 'doutes' : `ch-${props.story.chapters[target].id}`;
  // La feuille rend le défilement à la page avant qu'on bouge.
  setTimeout(() => document.getElementById(id)?.scrollIntoView({ behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' }), 60);
}
onMounted(() => {
  window.addEventListener('scroll', onScroll, { passive: true });
  measure();
});
onBeforeUnmount(() => {
  window.removeEventListener('scroll', onScroll);
  cancelAnimationFrame(frame);
  document.documentElement.removeAttribute('data-reading');
});
</script>

<style>
.ml-read { font-size: var(--read, 17px); line-height: 1.7; }
/* Lettrine : première phrase de l'histoire. */
.ml-dropcap::first-letter {
  float: left; font-family: var(--font-display); font-weight: 700;
  font-size: 3.35em; line-height: .84; padding: .06em .1em 0 0; color: var(--color-brand-700);
}
[data-theme='dark'] .ml-dropcap::first-letter { color: var(--color-brand-300); }
/* Lecture : la barre d'onglets du téléphone s'efface en descendant. */
[data-tour='tabbar'] { transition: transform .25s ease; }
[data-reading] [data-tour='tabbar'] { transform: translateY(150%); }
@media (prefers-reduced-motion: reduce) { [data-tour='tabbar'] { transition: none; } }
</style>
