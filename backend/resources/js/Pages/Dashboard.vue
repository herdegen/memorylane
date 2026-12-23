<template>
  <Head :title="$t('Accueil')" />
  <AppLayout>
    <div class="page-container">
      <div class="page-content flex flex-col gap-10 sm:gap-14 px-4 sm:px-6 lg:px-8">

        <!-- ============ La page du jour : la date et le mot d'accueil à
             gauche, les tirages posés à droite (téléphone : dessous) ============ -->
        <section class="-order-2 grid gap-6 lg:grid-cols-[20rem_minmax(0,1fr)] lg:gap-14 lg:items-center" data-tour="today">
          <div>
            <p class="font-hand text-[26px] sm:text-[32px] leading-none text-surface-700">{{ formattedToday }}</p>
            <h1 class="mt-3 font-display text-[34px] sm:text-5xl font-semibold leading-[1.08] text-surface-900 text-balance">
              {{ user ? $t('Bonjour, :name.', { name: user.name.split(' ')[0] }) : $t('Bonjour.') }}
            </h1>
            <template v-if="onThisDay.length">
              <p class="mt-4 text-[17px] leading-relaxed text-surface-600">{{ dayLine }}</p>
              <button type="button" class="btn-primary mt-5 min-h-11" @click="playMemories(0)">
                <svg class="w-3 h-3" fill="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path d="M8 5v14l11-7z" /></svg>
                {{ $t('Revivre en diaporama') }}
              </button>
            </template>
            <template v-else-if="personOfTheDay">
              <p class="mt-5 font-hand text-[26px] leading-none text-brand-700">{{ $t('La personne du jour') }}</p>
              <p class="mt-1.5 font-display text-2xl font-semibold text-surface-900">{{ personOfTheDay.name }}</p>
              <p class="mt-1.5 text-surface-600">{{ personOfTheDayLine }}</p>
              <Link :href="`/people/${personOfTheDay.id}`" class="btn-primary mt-5 min-h-11">{{ $t('Voir sa fiche') }}</Link>
            </template>
          </div>

          <div class="flex items-center lg:justify-between gap-8 overflow-x-auto sm:overflow-visible snap-x -mx-4 px-6 sm:mx-0 sm:px-2 py-3 [scrollbar-width:none]">
            <component
              :is="p.href ? Link : 'button'"
              v-for="(p, i) in prints"
              :key="p.media.id"
              :href="p.href"
              :type="p.href ? undefined : 'button'"
              class="shrink-0 snap-center max-w-[76vw] transition hover:-translate-y-1"
              :class="i % 2 ? 'sm:translate-y-6' : ''"
              :style="{ rotate: `${TILTS[i % TILTS.length]}deg` }"
              @click="p.href || playMemories(p.index)"
            >
              <!-- 1re photo = image principale du haut de page : pas de lazy -->
              <PhotoPrint
                :src="p.src"
                :date="p.media.taken_at"
                corners
                :eager="i === 0"
                img-class="block h-60 sm:h-64 w-auto min-w-32 max-w-full sm:max-w-60 object-cover"
              />
              <span class="mt-4 block text-center font-hand text-[25px] leading-none text-surface-900">{{ p.caption }}</span>
            </component>
            <PersonAvatar
              v-if="!prints.length && personOfTheDay"
              :name="personOfTheDay.name"
              :src="personOfTheDay.avatar_url"
              shape="none"
              eager
              class="w-52 aspect-[3/4] bg-surface-100"
              fallback-class="font-display text-7xl font-semibold text-surface-400"
            />
          </div>
        </section>

        <!-- Installer l'application (téléphone, hors appli installée) -->
        <InstallAppBanner />

        <!-- Invitations reçues dans un cercle -->
        <CircleInvitationsCard :initial-items="circleInvitations" />

        <!-- Personnes qui se sont identifiées sur mes photos -->
        <SelfTagsCard :initial-items="selfTags" />

        <!-- Médias ajoutés à SA fiche par d'autres, à valider -->
        <FichePendingCard :initial-items="fichePending" />

        <!-- Corrections proposées par une autre famille sur une fiche commune -->
        <SharedPeopleCard />

        <div class="grid gap-10 lg:grid-cols-[20rem_minmax(0,1fr)] lg:gap-14">
          <!-- ============ Fêtes & anniversaires ============ -->
          <section v-if="celebrations.length" class="leaf">
            <h2 class="font-hand text-[30px] leading-none text-surface-900">{{ $t('À souhaiter bientôt') }}</h2>
            <ul class="mt-3">
              <li v-for="(c, i) in shownCelebrations" :key="i" class="border-b border-surface-200">
                <Link :href="`/people/${c.person_id}`" class="group flex items-center gap-3 py-2.5">
                  <PersonAvatar :name="c.title" :src="c.avatar_url || undefined" :size="10" :img-class="c.kind === 'memorial' ? 'grayscale' : ''" fallback-class="bg-surface-100 text-surface-500 font-semibold" />
                  <span class="min-w-0">
                    <span class="block font-semibold leading-snug text-surface-900 group-hover:underline">{{ c.title }}</span>
                    <span class="block text-sm" :class="c.days_until === 0 ? 'text-brand-700 font-medium' : 'text-surface-500'">{{ c.sub }}</span>
                  </span>
                </Link>
              </li>
            </ul>
            <button
              v-if="celebrations.length > celebrationsShown"
              type="button"
              class="mt-1 min-h-11 text-sm font-semibold text-surface-700 underline underline-offset-4 hover:text-surface-900"
              :aria-expanded="allCelebrations"
              @click="allCelebrations = !allCelebrations"
            >{{ allCelebrations ? $t('Réduire') : $t('Voir plus') }}</button>
          </section>

          <!-- Récaps à la une : « Prénom au fil des ans » autour de son anniversaire -->
          <RecapStrip v-if="recaps.length" :recaps="recaps" class="leaf min-w-0" />
        </div>

        <!-- ============ Une histoire de famille ============ -->
        <Link v-if="story" :href="`/stories/${story.id}`" class="leaf group flex flex-col sm:flex-row gap-6 sm:gap-12 sm:items-center !pt-8">
          <PhotoPrint v-if="story.cover" :src="story.cover" corners class="sm:w-80 shrink-0 mx-1.5 sm:-rotate-1" img-class="w-full h-52 object-cover object-top" />
          <span class="min-w-0 max-w-xl">
            <span class="block font-hand text-[26px] leading-none text-brand-700">{{ story.new ? $t('Nouvelle histoire de famille') : $t('Une histoire de famille') }}</span>
            <span class="mt-2 block font-display text-2xl sm:text-[32px] font-semibold text-surface-900 leading-tight group-hover:underline">{{ story.title }}</span>
            <span v-if="story.summary" class="mt-2.5 block text-surface-600 line-clamp-3">{{ story.summary }}</span>
            <span class="mt-3 block text-sm font-semibold text-surface-900 underline underline-offset-4">{{ $tc('Lire l’histoire (:count chapitre)|Lire l’histoire (:count chapitres)', story.chapters) }}</span>
          </span>
        </Link>

        <!-- ============ Qui ressemble à qui ? (réglage LOOKALIKE_ENABLED) ============ -->
        <LookalikeCard v-if="lookalikeEnabled" class="leaf" />

        <!-- ============ Quêtes : complétez la mémoire familiale (téléphone : en premier) ============ -->
        <QuestCard data-tour="quests" class="leaf max-sm:-order-1" />

        <!-- ============ Notifications push (invitation, masquable) ============ -->
        <PushPromptCard />

        <!-- ============ Bien démarrer (masquable par personne) ============ -->
        <div
          v-if="guideVisible"
          class="relative flex flex-col sm:flex-row sm:items-center gap-4 sm:gap-5 leaf"
        >
          <button
            @click="hideGuide"
            class="absolute top-3 right-3 text-surface-400 hover:text-surface-600 transition"
            :title="$t('Ne plus afficher')"
            :aria-label="$t('Ne plus afficher')"
          >
            <svg class="w-4.5 h-4.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" /></svg>
          </button>
          <div class="w-13 h-13 rounded-xl bg-brand-100 flex items-center justify-center shrink-0">
            <svg class="w-6.5 h-6.5 text-brand-700" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" d="M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.747 0 3.332.477 4.5 1.253v13C19.832 18.477 18.247 18 16.5 18c-1.746 0-3.332.477-4.5 1.253" />
            </svg>
          </div>
          <div class="flex-1 min-w-0">
            <h2 class="text-base font-semibold text-surface-900">{{ $t('Bien démarrer avec MemoryLane') }}</h2>
            <p class="text-sm text-surface-500 mt-0.5">
              {{ $t('Importer vos photos, créer des albums, identifier les visages, partager avec vos proches — le guide pas à pas.') }}
            </p>
          </div>
          <Link href="/guide" class="btn-primary shrink-0">
            {{ $t('Ouvrir le guide') }}
            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7" /></svg>
          </Link>
        </div>

        <!-- ============ Accès rapide (ordinateur ; sur téléphone la barre d'onglets suffit) ============ -->
        <nav class="hidden sm:flex flex-wrap gap-x-10 gap-y-2 leaf font-display text-lg font-semibold text-surface-900" :aria-label="$t('Accès rapide')">
          <Link href="/media/upload" class="hover:underline underline-offset-4">{{ $t('Ajouter des photos') }}</Link>
          <Link href="/media" class="hover:underline underline-offset-4">{{ $t('Mes photos') }}</Link>
          <Link href="/people" class="hover:underline underline-offset-4">{{ isFriends ? $t('Amis') : $t('Proches') }}</Link>
          <Link :href="isFriends ? '/network' : '/family-tree'" class="hover:underline underline-offset-4">{{ isFriends ? $t('Réseau') : $t('Arbre') }}</Link>
        </nav>

      </div>
    </div>

    <!-- Diaporama des souvenirs -->
    <FullscreenSlideshow ref="memoriesSlideshow" :slides="memorySlides" :photo-duration="6000" :title="$t('Ce jour-là')" />
  </AppLayout>
</template>

<script setup>
import { ref, computed } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import axios from 'axios';
import AppLayout from '@/Layouts/AppLayout.vue';
import { formatLongDate } from '@/utils/format';
import { tc, intlLocale } from '@/i18n';
import FullscreenSlideshow from '@/Components/FullscreenSlideshow.vue';
import RecapStrip from '@/Components/RecapStrip.vue';
import PhotoPrint from '@/Components/PhotoPrint.vue';
import QuestCard from '@/Components/QuestCard.vue';
import PersonAvatar from '@/Components/PersonAvatar.vue';
import PushPromptCard from '@/Components/PushPromptCard.vue';
import InstallAppBanner from '@/Components/InstallAppBanner.vue';
import CircleInvitationsCard from '@/Components/CircleInvitationsCard.vue';
import SelfTagsCard from '@/Components/SelfTagsCard.vue';
import FichePendingCard from '@/Components/FichePendingCard.vue';
import SharedPeopleCard from '@/Components/SharedPeopleCard.vue';
import LookalikeCard from '@/Components/LookalikeCard.vue';
import { useAuth } from '@/Composables/useAuth';
import { useCircle } from '@/Composables/useCircle';
import { conversionUrl, slideUrl, thumbnailUrl } from '@/utils/media';

const { isFriends } = useCircle();

const { user } = useAuth();

const props = defineProps({
  recaps: { type: Array, default: () => [] },
  onThisDay: {
    type: Array,
    default: () => [],
  },
  celebrations: {
    type: Array,
    default: () => [],
  },
  personOfTheDay: {
    type: Object,
    default: null,
  },
  // Histoire mise en avant : { id, title, summary, kind, chapters, cover, main, new } ou null
  story: {
    type: Object,
    default: null,
  },
  showGuide: {
    type: Boolean,
    default: true,
  },
  // « Qui ressemble à qui ? » : la carte charge elle-même son contenu.
  lookalikeEnabled: {
    type: Boolean,
    default: false,
  },
  circleInvitations: {
    type: Array,
    default: () => [],
  },
  selfTags: {
    type: Array,
    default: () => [],
  },
  fichePending: {
    type: Array,
    default: () => [],
  },
});

// Une seule ligne (proches d'abord, classés par le serveur), sauf si plus de
// proches que ça sont à fêter le même jour : aucun n'est caché.
const LINE = 4;
const celebrationsShown = computed(() => Math.max(LINE, props.celebrations.filter((c) => c.close && c.days_until === 0).length));
const allCelebrations = ref(false);
const shownCelebrations = computed(() => (allCelebrations.value ? props.celebrations : props.celebrations.slice(0, celebrationsShown.value)));

const formattedToday = computed(() =>
  new Date().toLocaleDateString(intlLocale(), { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' })
);

// Phrase de la personne du jour : cercle famille / amis, et année de la
// photo la plus ancienne quand elle est connue.
const personOfTheDayLine = computed(() => {
  const p = props.personOfTheDay;
  if (!p) return '';
  const n = p.media_count;
  if (p.oldest_year) {
    return isFriends.value
      ? tc(':count photo dans vos souvenirs communs — la plus ancienne date de :year.|:count photos dans vos souvenirs communs — la plus ancienne date de :year.', n, { year: p.oldest_year })
      : tc(':count photo dans votre mémoire familiale — la plus ancienne date de :year.|:count photos dans votre mémoire familiale — la plus ancienne date de :year.', n, { year: p.oldest_year });
  }
  return isFriends.value
    ? tc(':count photo dans vos souvenirs communs.|:count photos dans vos souvenirs communs.', n)
    : tc(':count photo dans votre mémoire familiale.|:count photos dans votre mémoire familiale.', n);
});

// Tirages posés sur la page : une photo par année, puis d'autres de ces mêmes
// années tant qu'il reste de la place ; sans souvenir, ceux de la personne du jour.
const TILTS = [-1.4, 1, -0.6];
const PRINTS = 3;
const srcOf = (m) => conversionUrl(m, 'medium') || thumbnailUrl(m);
const prints = computed(() => {
  const groups = props.onThisDay;
  if (!groups.length) {
    return (props.personOfTheDay?.photos ?? []).filter(srcOf).slice(0, PRINTS)
      .map((m) => ({ media: m, src: srcOf(m), href: `/media/${m.id}`, caption: String(m.taken_at).slice(0, 4) }));
  }
  const taken = groups.map((_, i) => (i < PRINTS ? 1 : 0));
  let left = PRINTS - taken.reduce((a, b) => a + b, 0);
  for (let g = 0; left > 0 && g < groups.length; g++) {
    const extra = Math.min(left, groups[g].media.length - 1);
    taken[g] += extra;
    left -= extra;
  }
  return groups.flatMap((group, g) => group.media.slice(0, taken[g]).map((m, n) => ({
    media: m,
    src: srcOf(m),
    index: memoryOffset(g) + n,
    caption: `${group.year}, ${tc('il y a :count an|il y a :count ans', group.years_ago)}`,
  }))).filter((p) => p.src);
});

const dayLine = computed(() => {
  const years = props.onThisDay.map((g) => Number(g.year));
  const from = Math.min(...years);
  const to = Math.max(...years);
  const count = props.onThisDay.reduce((sum, g) => sum + g.media.length, 0);
  return from === to
    ? tc(':count photo prise ce jour-là, en :from.|:count photos prises ce jour-là, en :from.', count, { from })
    : tc(':count photo prise ce jour-là, de :from à :to.|:count photos prises ce jour-là, de :from à :to.', count, { from, to });
});

// ---- Diaporama des souvenirs (toutes années confondues) ----
const memoriesSlideshow = ref(null);

const memorySlides = computed(() =>
  props.onThisDay.flatMap((group) =>
    group.media.map((m) => ({
      key: m.id,
      type: m.type === 'video' ? 'video' : 'photo',
      src: slideUrl(m),
      label: m.title || null,
      chapter: tc('Il y a :count an|Il y a :count ans', group.years_ago),
      when: m.taken_at ? formatLongDate(m.taken_at) : null,
    }))
  )
);

// Index de la première slide d'un groupe (clic sur une carte année).
const memoryOffset = (groupIndex) =>
  props.onThisDay.slice(0, groupIndex).reduce((sum, g) => sum + g.media.length, 0);

const playMemories = (index) => memoriesSlideshow.value?.open(index);

// ---- Bloc « Bien démarrer » masquable (persisté par compte) ----
const guideVisible = ref(props.showGuide);

const hideGuide = async () => {
  guideVisible.value = false;
  try {
    await axios.post('/dashboard/hide-guide');
  } catch {
    // Sans gravité : le bloc réapparaîtra à la prochaine visite.
  }
};
</script>
