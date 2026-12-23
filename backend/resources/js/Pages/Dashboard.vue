<template>
  <Head :title="$t('Accueil')" />
  <AppLayout>
    <div class="page-container">
      <div class="page-content flex flex-col gap-6 sm:gap-9 px-4 sm:px-6 lg:px-8">

        <!-- Salutation -->
        <div class="order-first">
          <p class="font-hand text-2xl sm:text-[32px] leading-none text-surface-700">{{ formattedToday }}</p>
          <h1 class="mt-1.5 font-display text-[28px] sm:text-5xl font-semibold text-surface-900">
            {{ user ? $t('Bonjour, :name.', { name: user.name.split(' ')[0] }) : $t('Bonjour.') }}
          </h1>
        </div>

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

        <!-- Récaps à la une : « Prénom au fil des ans » autour de son anniversaire -->
        <RecapStrip v-if="recaps.length" :recaps="recaps" />

        <!-- ============ Souvenirs « Il y a N ans » : la page du jour, chaque
             photo dans le tirage de son époque ============ -->
        <div v-if="prints.length" class="sm:order-first" data-tour="today">
          <h2 class="sr-only">{{ $t('Vos souvenirs du jour') }}</h2>
          <div class="flex items-end gap-6 sm:gap-8 overflow-x-auto sm:flex-wrap sm:overflow-visible snap-x -mx-4 px-6 sm:mx-0 sm:px-2 pt-3 pb-3 [scrollbar-width:none]">
            <button
              v-for="(p, i) in prints"
              :key="p.media.id"
              type="button"
              class="group shrink-0 snap-center max-w-[78vw] text-left transition hover:-translate-y-1"
              :style="{ rotate: `${TILTS[i % TILTS.length]}deg` }"
              @click="playMemories(p.index)"
            >
              <!-- 1re photo = image principale du haut de page : pas de lazy -->
              <PhotoPrint
                v-if="p.src"
                :src="p.src"
                :date="p.media.taken_at"
                corners
                :eager="i === 0"
                img-class="block h-52 w-auto min-w-28 max-w-full sm:max-w-64 object-cover"
              />
              <span v-else class="block w-44 h-52 bg-surface-200"></span>
              <span class="mt-3 block text-center font-hand text-2xl leading-none text-surface-900">
                {{ p.year }}, {{ $tc('il y a :count an|il y a :count ans', p.years_ago) }}
              </span>
              <span v-if="p.more" class="mt-1 block text-center text-sm text-surface-500">{{ $tc('et :count autre photo|et :count autres photos', p.more) }}</span>
            </button>
            <div class="shrink-0 self-center max-w-72 pr-4">
              <p v-if="prints.length < 3" class="hidden sm:block mb-4 font-display text-2xl font-semibold leading-snug text-surface-900 text-balance">{{ $t('Ce jour-là, dans vos photos.') }}</p>
              <button type="button" class="btn-primary min-h-11" @click="playMemories(0)">
                <svg class="w-3 h-3" fill="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path d="M8 5v14l11-7z" /></svg>
                {{ $t('Revivre en diaporama') }}
              </button>
            </div>
          </div>
        </div>

        <!-- ============ Personne du jour (repli sans souvenir daté) ============ -->
        <div v-if="!prints.length && personOfTheDay" class="space-y-4 sm:order-first" data-tour="today">
          <h2 class="font-hand text-[28px] leading-none text-surface-900">{{ $t('La personne du jour') }}</h2>
          <div class="flex flex-col lg:flex-row lg:items-center gap-5 lg:gap-12">
            <div class="flex items-end gap-6 sm:gap-9 overflow-x-auto lg:overflow-visible snap-x -mx-4 px-6 sm:mx-0 sm:px-2 pt-2 pb-3 [scrollbar-width:none]">
              <Link
                v-for="(p, i) in personOfTheDay.photos.filter((x) => thumbnailUrl(x))"
                :key="p.id"
                :href="`/media/${p.id}`"
                class="shrink-0 snap-center max-w-[72vw] transition hover:-translate-y-1"
                :style="{ rotate: `${TILTS[i % TILTS.length]}deg` }"
              >
                <PhotoPrint
                  :src="conversionUrl(p, 'medium') || thumbnailUrl(p)"
                  :date="p.taken_at"
                  corners
                  :eager="i === 0"
                  img-class="block h-44 sm:h-52 w-auto min-w-24 max-w-full sm:max-w-64 object-cover"
                />
                <span class="mt-3 block text-center font-hand text-2xl leading-none text-surface-900">{{ String(p.taken_at).slice(0, 4) }}</span>
              </Link>
              <PersonAvatar
                v-if="!personOfTheDay.photos.length"
                :name="personOfTheDay.name"
                :src="personOfTheDay.avatar_url"
                shape="none"
                eager
                class="w-40 aspect-[3/4] bg-surface-100"
                fallback-class="font-display text-6xl font-semibold text-surface-400"
              />
            </div>
            <div class="lg:max-w-xs">
              <p class="font-display text-2xl sm:text-3xl font-semibold text-surface-900">{{ personOfTheDay.name }}</p>
              <p class="mt-2 text-surface-600">{{ personOfTheDayLine }}</p>
              <Link :href="`/people/${personOfTheDay.id}`" class="btn-primary mt-4 min-h-11">{{ $t('Voir sa fiche') }}</Link>
            </div>
          </div>
        </div>

        <!-- ============ Fêtes & anniversaires ============ -->
        <div v-if="celebrations.length > 0" class="space-y-4">
          <h2 class="font-hand text-[28px] leading-none text-surface-900">{{ $t('À souhaiter bientôt') }}</h2>
          <div class="flex flex-nowrap gap-3 overflow-x-auto [scrollbar-width:none] -mx-4 px-4 sm:-mx-1 sm:px-1 py-1"
            :class="{ 'sm:flex-wrap': allCelebrations || celebrationsShown > LINE }"
          >
            <Link
              v-for="(c, i) in shownCelebrations"
              :key="i"
              :href="`/people/${c.person_id}`"
              class="flex items-center gap-3 py-2.5 pl-3 pr-5 bg-white rounded-full shadow-warm-sm transition hover:shadow-warm-md shrink-0 whitespace-nowrap"
              :class="[
                c.days_until === 0 ? 'border' : 'border border-dashed opacity-80 hover:opacity-100',
                c.kind === 'memorial' ? 'border-surface-300' : (c.days_until === 0 ? 'border-brand-300' : 'border-surface-300'),
              ]"
            >
              <div
                class="w-11 h-11 rounded-full overflow-hidden flex items-center justify-center shrink-0"
                :class="c.kind === 'memorial' ? 'bg-surface-100' : 'bg-brand-100'"
              >
                <img v-if="c.avatar_url" :src="c.avatar_url" class="w-full h-full object-cover" :class="{ grayscale: c.kind === 'memorial' }" loading="lazy" decoding="async" />
                <span v-else class="text-lg">{{ c.emoji }}</span>
              </div>
              <div>
                <div class="text-sm font-semibold text-surface-900">{{ c.emoji }} {{ c.title }}</div>
                <div class="text-xs text-surface-500">{{ c.sub }}</div>
              </div>
            </Link>
            <button
              v-if="celebrations.length > celebrationsShown"
              type="button"
              class="shrink-0 min-h-11 px-4 rounded-full text-sm font-semibold text-brand-700 dark:text-brand-300 hover:bg-surface-100 whitespace-nowrap"
              :aria-expanded="allCelebrations"
              @click="allCelebrations = !allCelebrations"
            >{{ allCelebrations ? $t('Réduire') : $t('Voir plus') }}</button>
          </div>
        </div>

        <!-- ============ Une histoire de famille ============ -->
        <Link
          v-if="story"
          :href="`/stories/${story.id}`"
          class="group flex flex-col sm:flex-row overflow-hidden bg-white border border-surface-200 rounded-2xl hover:border-brand-400 hover:shadow-warm-md transition"
        >
          <div v-if="story.cover" class="relative sm:w-56 h-36 sm:h-auto shrink-0 bg-surface-100 overflow-hidden">
            <img :src="story.cover" alt="" class="absolute inset-0 w-full h-full object-cover object-top" loading="lazy" decoding="async" />
          </div>
          <div class="p-4 sm:p-5 flex flex-col gap-1.5 min-w-0">
            <span class="text-xs font-semibold uppercase tracking-wider text-brand-600">{{ story.new ? $t('Nouvelle histoire de famille') : $t('Une histoire de famille') }}</span>
            <span class="font-display text-xl font-bold text-surface-900 leading-snug">{{ story.title }}</span>
            <span v-if="story.summary" class="text-sm text-surface-600 line-clamp-3">{{ story.summary }}</span>
            <span class="mt-1 text-sm font-semibold text-brand-700 group-hover:underline">{{ $tc('Lire l’histoire (:count chapitre)|Lire l’histoire (:count chapitres)', story.chapters) }} →</span>
          </div>
        </Link>

        <!-- ============ Qui ressemble à qui ? (réglage LOOKALIKE_ENABLED) ============ -->
        <LookalikeCard v-if="lookalikeEnabled" />

        <!-- ============ Quêtes : complétez la mémoire familiale (téléphone : en premier) ============ -->
        <QuestCard data-tour="quests" class="order-first sm:order-none" />

        <!-- ============ Notifications push (invitation, masquable) ============ -->
        <PushPromptCard />

        <!-- ============ Bien démarrer (masquable par personne) ============ -->
        <div
          v-if="guideVisible"
          class="relative flex flex-col sm:flex-row sm:items-center gap-4 sm:gap-5 bg-linear-to-br from-brand-50 to-white border border-brand-200 rounded-2xl px-4 sm:px-7 py-4 sm:py-5"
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

        <!-- ============ Accès rapide (desktop ; sur téléphone la barre d'onglets suffit) ============ -->
        <div class="hidden sm:block">
          <h2 class="text-sm font-semibold uppercase tracking-wider text-surface-400 mb-4">{{ $t('Accès rapide') }}</h2>
          <div class="grid grid-cols-2 lg:grid-cols-4 gap-4">
            <Link href="/media/upload" class="action-card group">
              <div class="flex items-start gap-4">
                <div class="action-card-icon action-card-icon--brand shrink-0">
                  <svg class="icon" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12" />
                  </svg>
                </div>
                <div>
                  <h3 class="font-semibold text-surface-900">{{ $t('Ajouter des photos') }}</h3>
                  <p class="text-sm text-surface-500 mt-0.5">{{ $t('Depuis le téléphone ou l\'ordinateur') }}</p>
                </div>
              </div>
            </Link>

            <Link href="/media" class="action-card group">
              <div class="flex items-start gap-4">
                <div class="action-card-icon action-card-icon--teal shrink-0">
                  <svg class="icon" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z" />
                  </svg>
                </div>
                <div>
                  <h3 class="font-semibold text-surface-900">{{ $t('Mes photos') }}</h3>
                  <p class="text-sm text-surface-500 mt-0.5">{{ $t('Tous vos médias') }}</p>
                </div>
              </div>
            </Link>

            <Link href="/people" class="action-card group">
              <div class="flex items-start gap-4">
                <div class="action-card-icon action-card-icon--rose shrink-0">
                  <svg class="icon" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0z" />
                  </svg>
                </div>
                <div>
                  <h3 class="font-semibold text-surface-900">{{ isFriends ? $t('Amis') : $t('Proches') }}</h3>
                  <p class="text-sm text-surface-500 mt-0.5">{{ isFriends ? $t('Les fiches du cercle') : $t('Votre famille') }}</p>
                </div>
              </div>
            </Link>

            <Link :href="isFriends ? '/network' : '/family-tree'" class="action-card group">
              <div class="flex items-start gap-4">
                <div class="action-card-icon action-card-icon--violet shrink-0">
                  <svg class="icon" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3.055 11H5a2 2 0 012 2v1a2 2 0 002 2 2 2 0 012 2v2.945M8 3.935V5.5A2.5 2.5 0 0010.5 8h.5a2 2 0 012 2 2 2 0 104 0 2 2 0 012-2h1.064M15 20.488V18a2 2 0 012-2h3.064" />
                  </svg>
                </div>
                <div>
                  <h3 class="font-semibold text-surface-900">{{ isFriends ? $t('Réseau') : $t('Arbre') }}</h3>
                  <p class="text-sm text-surface-500 mt-0.5">{{ isFriends ? $t('Qui apparaît avec qui') : $t('Généalogie') }}</p>
                </div>
              </div>
            </Link>
          </div>
        </div>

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
// années tant qu'il reste de la place. `more` : ce que le diaporama ajoute.
const TILTS = [-1.2, 0.8, -0.5, 1];
const PRINTS = 4;
const prints = computed(() => {
  const groups = props.onThisDay;
  const taken = groups.map((_, i) => (i < PRINTS ? 1 : 0));
  let left = PRINTS - taken.reduce((a, b) => a + b, 0);
  for (let g = 0; left > 0 && g < groups.length; g++) {
    const extra = Math.min(left, groups[g].media.length - 1);
    taken[g] += extra;
    left -= extra;
  }
  return groups.flatMap((group, g) => group.media.slice(0, taken[g]).map((m, k) => ({
    media: m,
    src: conversionUrl(m, 'medium') || thumbnailUrl(m),
    year: group.year,
    years_ago: group.years_ago,
    index: memoryOffset(g) + k,
    more: k === taken[g] - 1 ? group.media.length - taken[g] : 0,
  })));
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
