<template>
  <Head :title="$t('Histoires')" />
  <AppLayout>
    <MemorySegments />
    <div class="max-w-6xl mx-auto py-4 sm:py-9 px-4 sm:px-8 flex flex-col gap-6">
      <!-- En-tête -->
      <div class="flex items-end justify-between gap-4">
        <div class="min-w-0">
          <h1 class="font-display text-[26px] sm:text-4xl font-bold text-surface-900">{{ $t('Histoires') }}</h1>
          <p class="mt-1.5 text-sm text-surface-500">{{ subtitle }}</p>
        </div>
        <Link href="/stories/create" class="btn-primary shrink-0" data-tour="new-story">{{ $t('Raconter une histoire') }}</Link>
      </div>

      <template v-if="stories.length">
        <!-- Recherche, rangement, filtres -->
        <div class="flex flex-col gap-3">
          <div class="flex flex-col sm:flex-row gap-3 sm:items-center">
            <label class="sm:flex-1 flex items-center gap-2.5 h-11 shrink-0 px-4 rounded-full bg-white border border-surface-300 text-surface-500 focus-within:border-brand-500 focus-within:ring-2 focus-within:ring-brand-100">
              <svg class="w-4 h-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" d="M21 21l-5-5m2-5a7 7 0 11-14 0 7 7 0 0114 0z" /></svg>
              <span class="sr-only">{{ $t('Chercher une histoire') }}</span>
              <input v-model="query" type="search" :placeholder="$t('Une personne, un lieu, un mot…')" class="w-full border-0 bg-transparent p-0 text-base sm:text-sm text-surface-900 focus:ring-0" />
            </label>
            <div class="grid grid-cols-2 p-1 rounded-full bg-surface-100 gap-1 shrink-0" role="group" :aria-label="$t('Rangement')">
              <button
                v-for="v in views"
                :key="v.key"
                type="button"
                :aria-pressed="view === v.key"
                class="h-9 px-4 rounded-full text-sm transition-colors"
                :class="view === v.key ? 'bg-white shadow-sm font-semibold text-surface-900' : 'text-surface-600 hover:text-surface-900'"
                @click="view = v.key"
              >{{ v.label }}</button>
            </div>
          </div>
          <div class="flex gap-2 overflow-x-auto -mx-4 px-4 sm:mx-0 sm:px-0 sm:flex-wrap text-sm">
            <button
              v-for="e in epochs"
              :key="e.key"
              type="button"
              :aria-pressed="epoch === e.key"
              class="shrink-0 h-8 px-3.5 rounded-full border transition-colors"
              :class="epoch === e.key ? 'bg-surface-900 border-surface-900 text-white dark:bg-surface-100 dark:text-surface-900' : 'bg-white border-surface-300 text-surface-700 hover:border-surface-400'"
              @click="epoch = e.key"
            >{{ e.label }}<span v-if="e.count !== null" class="opacity-70"> · {{ e.count }}</span></button>
            <span class="shrink-0 w-px h-6 self-center bg-surface-300 mx-1" aria-hidden="true"></span>
            <button
              v-if="unreadCount && unreadCount < stories.length"
              type="button"
              :aria-pressed="onlyUnread"
              class="shrink-0 h-8 px-3.5 rounded-full border transition-colors"
              :class="onlyUnread ? 'bg-surface-900 border-surface-900 text-white dark:bg-surface-100 dark:text-surface-900' : 'bg-white border-surface-300 text-surface-700 hover:border-surface-400'"
              @click="onlyUnread = !onlyUnread"
            >{{ $t('Pas encore lues') }} · {{ unreadCount }}</button>
            <button
              v-if="draftCount"
              type="button"
              :aria-pressed="onlyDrafts"
              class="shrink-0 h-8 px-3.5 rounded-full border border-dashed transition-colors"
              :class="onlyDrafts ? 'bg-surface-900 border-surface-900 text-white dark:bg-surface-100 dark:text-surface-900' : 'bg-white border-surface-400 text-surface-700'"
              @click="onlyDrafts = !onlyDrafts"
            >{{ $t('Mes brouillons') }} · {{ draftCount }}</button>
          </div>
        </div>

        <!-- À lire ensuite -->
        <Link
          v-if="nextStory && !filtering"
          :href="`/stories/${nextStory.id}`"
          class="group flex flex-col sm:flex-row rounded-2xl bg-white border border-surface-200 overflow-hidden hover:border-brand-400 transition"
        >
          <div class="sm:w-80 shrink-0 h-32 sm:h-auto relative flex flex-col justify-between p-5" :style="coverStyle(nextStory)">
            <img v-if="nextStory.cover?.url" :src="nextStory.cover.url" alt="" class="absolute inset-0 w-full h-full object-cover object-top" loading="lazy" />
            <span class="relative text-xs font-bold tracking-widest uppercase" :class="nextStory.cover?.url ? 'self-start px-2 py-0.5 rounded bg-black/55 text-white' : ''">{{ $t('À lire ensuite') }}</span>
            <span v-if="!nextStory.cover?.url && nextStory.years" class="relative font-display text-4xl sm:text-5xl font-bold leading-none">{{ nextStory.years[0] }}<br class="hidden sm:block" /> – {{ nextStory.years[1] }}</span>
          </div>
          <div class="p-5 sm:p-7 flex flex-col gap-2 min-w-0">
            <StoryBadges :story="nextStory" />
            <h2 class="font-display text-2xl sm:text-3xl font-bold text-surface-900 leading-tight">{{ nextStory.title }}</h2>
            <p v-if="nextStory.summary" class="text-[15px] text-surface-600 line-clamp-3">{{ nextStory.summary }}</p>
            <p class="mt-auto pt-1 text-sm text-surface-500">
              <template v-if="nextStory.main">{{ nextStory.main.name }}<template v-if="nextStory.main.relation"> · <span class="font-semibold text-surface-800">{{ nextStory.main.relation }}</span></template> · </template>
              {{ $tc(':count chapitre|:count chapitres', nextStory.chapters_count) }} · {{ $t(':count min de lecture', { count: nextStory.minutes }) }}
            </p>
          </div>
        </Link>

        <!-- Par grand-parent -->
        <div v-if="view === 'family'" class="grid gap-5 lg:grid-cols-2 min-w-0">
          <section
            v-for="sec in shownSections"
            :key="sec.key"
            class="min-w-0 rounded-2xl bg-white border border-surface-200 p-4 sm:p-6 flex flex-col gap-4"
            :class="sec.wide ? 'lg:col-span-2' : ''"
          >
            <div class="flex items-center gap-3">
              <span class="w-10 h-10 shrink-0 rounded-full flex items-center justify-center font-bold" :style="tintStyle(sec)">{{ sec.initial }}</span>
              <div class="min-w-0">
                <h2 class="font-display text-xl font-bold text-surface-900">{{ sec.title }}</h2>
                <p class="text-sm text-surface-500">
                  {{ sec.sub }}<template v-if="sec.items.length"><template v-if="sec.sub"> · </template>{{ $tc(':count histoire|:count histoires', sec.items.length) }}</template>
                </p>
              </div>
            </div>
            <div v-if="!sec.items.length" class="rounded-xl border border-dashed border-surface-300 px-4 py-4 flex flex-wrap items-center justify-between gap-3">
              <p class="text-sm text-surface-600">{{ $t('Pas encore d’histoire de ce côté.') }}</p>
              <Link href="/stories/create" class="text-sm font-semibold text-brand-700 dark:text-brand-300 hover:underline">{{ $t('Écrire la première') }}</Link>
            </div>
            <!-- Téléphone : une rangée qui défile ; ordinateur : une grille. -->
            <div v-else class="flex gap-3 overflow-x-auto snap-x -mx-4 px-4 pb-1 sm:mx-0 sm:px-0 sm:pb-0 sm:grid sm:gap-4 sm:overflow-visible" :class="sec.wide ? 'sm:grid-cols-2 xl:grid-cols-3' : ''">
              <StoryCard v-for="s in sec.items" :key="s.id" :story="s" :tint="tintStyle(sec)" />
            </div>
          </section>
        </div>

        <!-- Par époque : la frise -->
        <div v-else class="flex flex-col gap-5">
          <section class="rounded-2xl bg-white border border-surface-200 p-4 sm:p-6 overflow-x-auto" :aria-label="$t('Frise des histoires')">
            <div class="relative min-w-[720px]" :style="{ height: `${frise.height}px` }">
              <template v-for="tk in frise.ticks" :key="tk.year">
                <div class="absolute top-0 bottom-7 border-l border-surface-200" :class="tk.dashed ? 'border-dashed' : ''" :style="{ left: `${tk.x}%` }"></div>
                <span class="absolute bottom-0 -translate-x-1/2 text-xs text-surface-500" :style="{ left: `${tk.x}%` }">{{ tk.year }}</span>
              </template>
              <Link
                v-for="(b, i) in frise.bars"
                :key="b.story.id"
                :href="`/stories/${b.story.id}`"
                class="absolute left-0 right-0 h-12 group"
                :style="{ top: `${12 + i * 54}px` }"
              >
                <span class="absolute top-0 text-sm font-semibold text-surface-900 whitespace-nowrap group-hover:underline" :style="{ left: `${b.labelX}%` }">
                  {{ b.story.title }}
                  <span class="font-normal text-surface-500">· {{ b.story.years[0] }} – {{ b.story.years[1] }}<template v-if="!b.story.published"> · {{ $t('brouillon') }}</template><template v-if="b.story.read"> · {{ $t('lu') }} ✓</template></span>
                </span>
                <span class="absolute top-6 h-3 rounded-full" :style="{ left: `${b.x}%`, width: `${Math.max(b.w, 0.6)}%`, background: b.color, opacity: b.story.read ? 0.55 : 1 }"></span>
              </Link>
            </div>
            <p v-if="frise.compressed" class="mt-3 text-xs text-surface-500">{{ $t('Échelle resserrée avant 1700.') }}</p>
          </section>
          <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
            <StoryCard v-for="s in chronological" :key="s.id" :story="s" :tint="tintStyle(sectionOf(s))" />
          </div>
        </div>

        <p v-if="filtering && !filtered.length" class="text-center text-surface-500 py-10">{{ $t('Aucune histoire ne correspond.') }}</p>
      </template>

      <div v-else class="rounded-2xl border border-dashed border-surface-300 px-6 py-12 text-center flex flex-col items-center gap-3">
        <p class="font-display text-xl text-surface-900">{{ $t('Aucune histoire pour l’instant') }}</p>
        <p class="max-w-md text-sm text-surface-500">{{ $t('Une anecdote de grand-père, un voyage, une affaire retrouvée dans les archives : racontez-la, la famille pourra la lire et la compléter.') }}</p>
        <Link href="/stories/create" class="btn-primary">{{ $t('Raconter une histoire') }}</Link>
      </div>
    </div>
  </AppLayout>
</template>

<script setup>
import { computed, ref, h } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import MemorySegments from '@/Components/MemorySegments.vue';
import { storyKindLabel as kindLabel } from '@/utils/stories';
import { t, tc } from '@/i18n';

const props = defineProps({
  stories: { type: Array, default: () => [] },
  sections: { type: Array, default: () => [] },
  next: { type: String, default: null },
});

// Une teinte par section (grand-parent), dans l'ordre.
const TINTS = [
  { bg: '#ccfbf1', ink: '#134e4a', bar: '#0f766e' },
  { bg: '#dcfce7', ink: '#14532d', bar: '#15803d' },
  { bg: '#ede9fe', ink: '#4c1d95', bar: '#6d28d9' },
  { bg: '#dbeafe', ink: '#1e3a8a', bar: '#1d4ed8' },
];
const OTHERS = { bg: '#f5f5f4', ink: '#44403c', bar: '#78716c' };
const tintOf = (key) => {
  if (key === 'others' || key === 'all') return OTHERS;
  const i = props.sections.findIndex((s) => s.key === key);
  return i < 0 ? OTHERS : TINTS[i % TINTS.length];
};
const tintStyle = (sec) => {
  const c = tintOf(sec?.key);
  return { backgroundColor: c.bg, color: c.ink };
};
const sectionOf = (s) => props.sections.find((x) => x.key === s.section) || { key: 'others' };
const coverStyle = (s) => tintStyle(sectionOf(s));

// ---- Filtres ------------------------------------------------------------------
const view = ref('family');
const views = [{ key: 'family', label: t('Par grand-parent') }, { key: 'time', label: t('Par époque') }];
const query = ref('');
const epoch = ref('all');
const onlyUnread = ref(false);
const onlyDrafts = ref(false);
const plain = (s) => (s || '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
const EPOCHS = [
  { key: 'old', label: t('Avant 1700'), from: 0, to: 1699 },
  { key: '18', label: t('XVIIIᵉ siècle'), from: 1700, to: 1799 },
  { key: '19', label: t('XIXᵉ siècle'), from: 1800, to: 1899 },
  { key: '20', label: t('XXᵉ siècle'), from: 1900, to: 1999 },
  { key: '21', label: t('XXIᵉ siècle'), from: 2000, to: 2999 },
];
const inEpoch = (s, e) => s.years && s.years[0] <= e.to && s.years[1] >= e.from;
const epochs = computed(() => [
  { key: 'all', label: t('Toutes'), count: null },
  ...EPOCHS.map((e) => ({ ...e, count: props.stories.filter((s) => inEpoch(s, e)).length })).filter((e) => e.count),
]);
const unreadCount = computed(() => props.stories.filter((s) => s.published && !s.read).length);
const draftCount = computed(() => props.stories.filter((s) => !s.published && s.mine).length);
const filtering = computed(() => query.value.trim() !== '' || epoch.value !== 'all' || onlyUnread.value || onlyDrafts.value);
const filtered = computed(() => {
  const q = plain(query.value.trim());
  const e = EPOCHS.find((x) => x.key === epoch.value);
  return props.stories.filter((s) => (!q || plain(`${s.title} ${s.summary || ''} ${s.names || ''}`).includes(q))
    && (!e || inEpoch(s, e))
    && (!onlyUnread.value || (s.published && !s.read))
    && (!onlyDrafts.value || (!s.published && s.mine)));
});

const subtitle = computed(() => {
  const ys = props.stories.flatMap((s) => s.years || []);
  const span = ys.length ? t(', de :from à :to', { from: Math.min(...ys), to: Math.max(...ys) }) : '';
  const read = props.stories.filter((s) => s.read).length;
  return tc(':count histoire de famille|:count histoires de famille', props.stories.length) + span + (read ? ` · ${tc(':count lue|:count lues', read)}` : '');
});

const nextStory = computed(() => props.stories.find((s) => s.id === props.next) || null);

// ---- Par grand-parent : les lues à la fin (à droite) --------------------------
const shownSections = computed(() => {
  const list = props.sections.map((sec) => {
    const items = filtered.value.filter((s) => s.section === sec.key);
    return { ...sec, items: [...items.filter((s) => !s.read), ...items.filter((s) => s.read)] };
  }).filter((sec) => sec.items.length || (!filtering.value && sec.empty));
  // Une section de plus de deux histoires prend toute la largeur.
  return list.map((sec) => ({ ...sec, wide: sec.items.length > 2 || list.length === 1 }));
});

// ---- Par époque : la frise ------------------------------------------------------
const chronological = computed(() => [...filtered.value].filter((s) => s.years).sort((a, b) => a.years[0] - b.years[0]));
const frise = computed(() => {
  const list = chronological.value;
  if (!list.length) return { bars: [], ticks: [], height: 60, compressed: false };
  const min = Math.min(...list.map((s) => s.years[0]));
  const max = Math.max(...list.map((s) => s.years[1]), new Date().getFullYear());
  // Avant 1700 : échelle resserrée (moins d'un quart de la largeur).
  const compressed = min < 1700;
  const start = compressed ? Math.floor(min / 100) * 100 : Math.floor(min / 50) * 50;
  const x = (y) => {
    if (!compressed) return ((y - start) / Math.max(1, max - start)) * 100;
    if (y < 1700) return ((y - start) / (1700 - start)) * 22;
    return 22 + ((y - 1700) / (max - 1700)) * 78;
  };
  const from = compressed ? 1700 : start;
  const step = max - from > 200 ? 50 : 25;
  const ticks = [];
  if (compressed) ticks.push({ year: start, x: 0, dashed: true });
  for (let y = from; y <= max; y += step) ticks.push({ year: y, x: x(y), dashed: false });
  const bars = list.map((s) => {
    const x0 = x(s.years[0]);
    return { story: s, x: x0, w: x(s.years[1]) - x0, labelX: Math.min(x0, 55), color: tintOf(s.section).bar };
  });
  return { bars, ticks, height: 12 + list.length * 54 + 34, compressed };
});

// ---- Cartes -------------------------------------------------------------------
const StoryBadges = (p) => {
  const s = p.story;
  const badges = [h('span', { class: 'px-2 py-0.5 rounded-full bg-brand-100 text-brand-800 dark:bg-brand-500/15 dark:text-brand-300 font-semibold' }, kindLabel(s.kind))];
  if (!s.published) badges.push(h('span', { class: 'px-2 py-0.5 rounded-full border border-dashed border-surface-400 text-surface-600 font-semibold' }, t('Brouillon')));
  if (s.uncertain) badges.push(h('span', { class: 'px-2 py-0.5 rounded-full bg-violet-100 text-violet-800 dark:bg-violet-500/15 dark:text-violet-200 font-semibold' }, t('En partie non prouvée')));
  return h('div', { class: 'flex flex-wrap gap-1.5 text-xs' }, badges);
};
StoryBadges.props = ['story'];

const StoryCard = (p) => {
  const s = p.story;
  const cover = s.cover?.url ? s.cover : null; // un document sans image : les années
  const years = s.years ? h('span', { class: 'font-display text-2xl font-bold leading-tight' }, [String(s.years[0]), h('br'), `– ${s.years[1]}`]) : null;
  return h(Link, {
    href: `/stories/${s.id}`,
    class: ['group w-64 shrink-0 snap-start sm:w-auto flex flex-col rounded-2xl border border-surface-200 bg-white overflow-hidden hover:border-brand-400 transition', s.read ? 'opacity-75' : ''],
  }, () => [
    h('div', { class: 'relative h-28 flex items-start justify-between p-4', style: cover ? {} : p.tint }, [
      cover ? h('img', { src: cover.url, alt: '', class: 'absolute inset-0 w-full h-full object-cover object-top', loading: 'lazy' }) : years,
      s.read ? h('span', { class: 'relative ml-auto inline-flex items-center gap-1 px-2 py-0.5 rounded-full bg-white text-green-800 text-xs font-bold shadow-sm' }, [
        h('svg', { class: 'w-3 h-3', viewBox: '0 0 24 24', fill: 'none', stroke: 'currentColor', 'stroke-width': 3, 'aria-hidden': 'true' }, [h('path', { d: 'M5 12l5 5L20 7', 'stroke-linecap': 'round', 'stroke-linejoin': 'round' })]),
        t('Lu'),
      ]) : null,
    ]),
    h('div', { class: 'p-4 flex flex-col gap-1.5 flex-1' }, [
      h(StoryBadges, { story: s }),
      h('h3', { class: 'font-display text-lg font-bold text-surface-900 leading-snug group-hover:underline' }, s.title),
      s.main ? h('p', { class: 'text-sm text-surface-600' }, [s.main.name, s.main.relation ? [' · ', h('span', { class: 'font-semibold text-surface-800' }, s.main.relation)] : null]) : null,
      h('p', { class: 'text-xs text-surface-500' }, [
        tc(':count chapitre|:count chapitres', s.chapters_count), ' · ', t(':count min de lecture', { count: s.minutes }),
        s.questions_count ? ` · ${tc(':count question ouverte|:count questions ouvertes', s.questions_count)}` : '',
      ]),
    ]),
  ]);
};
StoryCard.props = ['story', 'tint'];
</script>
