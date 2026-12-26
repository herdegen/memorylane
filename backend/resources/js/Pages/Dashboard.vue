<template>
  <Head :title="$t('Accueil')" />
  <AppLayout>
    <div class="page-container">
      <div class="page-content flex flex-col gap-10 sm:gap-14 px-4 sm:px-6 lg:px-8">

        <!-- ============ Mot d'accueil ============ -->
        <header class="-order-4">
          <p class="font-hand text-xl sm:text-2xl leading-none text-surface-600">{{ formattedToday }}</p>
          <h1 class="mt-2 font-display text-[34px] sm:text-5xl font-semibold leading-tight text-surface-900">
            {{ user ? $t('Bonjour, :name.', { name: user.name.split(' ')[0] }) : $t('Bonjour.') }}
          </h1>
        </header>

        <!-- Récaps : en haut, sur téléphone seulement (ordinateur : page Récaps) -->
        <RecapStrip v-if="recaps.length" :recaps="recaps" class="sm:hidden -order-3" />

        <!-- ============ Un seul sujet par jour : les souvenirs du jour, sinon
             une personne. Photos et texte côte à côte, même avec une photo ============ -->
        <section v-if="onThisDay.length || personOfTheWeek" class="-order-1" data-tour="today">
          <h2 class="font-display text-2xl font-semibold text-surface-900">{{ onThisDay.length ? $t('Vos souvenirs du jour') : $t('La personne de la semaine') }}</h2>
          <div class="mt-5 flex flex-col lg:flex-row lg:items-center gap-6 lg:gap-14">
            <div class="flex items-center gap-8 sm:gap-10 overflow-x-auto sm:overflow-visible snap-x -mx-4 px-6 sm:mx-0 sm:px-2 py-3 shrink-0 [scrollbar-width:none]">
              <component
                :is="p.href ? Link : 'button'"
                v-for="(p, i) in prints"
                :key="p.media.id"
                :href="p.href"
                :type="p.href ? undefined : 'button'"
                class="shrink-0 snap-center max-w-[76vw] transition hover:-translate-y-1"
                :style="{ rotate: `${TILTS[i % TILTS.length]}deg` }"
                @click="p.href || playMemories(p.index)"
              >
                <!-- 1re photo = image principale du haut de page : pas de lazy -->
                <PhotoPrint
                  :src="p.src"
                  :date="p.media.taken_at"
                  corners
                  :eager="i === 0"
                  :img-class="['block w-auto min-w-32 max-w-full object-cover', prints.length === 1 ? 'h-64 sm:h-80 sm:max-w-md' : 'h-56 sm:h-60 sm:max-w-60']"
                />
                <span v-if="p.caption" class="mt-4 block text-center font-hand text-xl leading-none text-surface-900">{{ p.caption }}</span>
              </component>
              <PersonAvatar
                v-if="!prints.length && personOfTheWeek"
                :name="personOfTheWeek.name"
                :src="personOfTheWeek.avatar_url"
                shape="none"
                eager
                class="w-48 aspect-[3/4] bg-surface-100"
                fallback-class="font-display text-7xl font-semibold text-surface-400"
              />
            </div>
            <div v-if="onThisDay.length" class="max-w-xs">
              <p class="text-[17px] leading-relaxed text-surface-600">{{ dayLine }}</p>
              <button type="button" class="btn-primary mt-4 min-h-11" @click="playMemories(0)">
                <svg class="w-3 h-3" fill="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path d="M8 5v14l11-7z" /></svg>
                {{ $t('Revivre en diaporama') }}
              </button>
            </div>
            <div v-else class="max-w-xs">
              <p class="font-display text-2xl font-semibold leading-snug text-surface-900">{{ personOfTheWeek.name }}</p>
              <p class="mt-2 text-surface-600">{{ personOfTheWeekLine }}</p>
              <Link :href="`/people/${personOfTheWeek.id}`" class="btn-secondary mt-4 min-h-11">{{ $t('Voir sa fiche') }}</Link>
            </div>
          </div>
        </section>

        <!-- ============ …ou une histoire pas encore lue ============ -->
        <Link v-if="story" :href="`/stories/${story.id}`" class="-order-1 group flex flex-col sm:flex-row gap-6 sm:gap-12 sm:items-center">
          <PhotoPrint v-if="story.cover" :src="story.cover" corners class="sm:w-80 shrink-0 mx-1.5 sm:-rotate-1" img-class="w-full h-52 object-cover object-top" />
          <span class="min-w-0 max-w-xl">
            <span class="block font-hand text-[22px] leading-none text-brand-700">{{ story.new ? $t('Nouvelle histoire de famille') : $t('Une histoire de famille') }}</span>
            <span class="mt-2 block font-display text-2xl sm:text-[32px] font-semibold text-surface-900 leading-tight group-hover:underline">{{ story.title }}</span>
            <span v-if="story.summary" class="mt-2.5 block text-surface-600 line-clamp-3">{{ story.summary }}</span>
            <span class="mt-3 block text-sm font-semibold text-surface-900 underline underline-offset-4">{{ $tc('Lire l’histoire (:count chapitre)|Lire l’histoire (:count chapitres)', story.chapters) }}</span>
          </span>
        </Link>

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

        <!-- ============ Quêtes : complétez la mémoire familiale (téléphone : en premier) ============ -->
        <QuestCard data-tour="quests" class="max-sm:-order-2" />

        <!-- ============ Fêtes & anniversaires : une ligne ============ -->
        <section v-if="celebrations.length" class="leaf">
          <div class="flex items-baseline justify-between gap-3">
            <h2 class="font-display text-2xl font-semibold text-surface-900">{{ $t('À souhaiter bientôt') }}</h2>
            <button
              v-if="celebrations.length > celebrationsShown"
              type="button"
              class="min-h-10 text-sm font-semibold text-surface-700 underline underline-offset-4 hover:text-surface-900"
              :aria-expanded="allCelebrations"
              @click="allCelebrations = !allCelebrations"
            >{{ allCelebrations ? $t('Réduire') : $t('Voir plus') }}</button>
          </div>
          <ul class="mt-3 grid gap-x-10 gap-y-1 sm:grid-cols-2 lg:grid-cols-4">
            <li v-for="(c, i) in shownCelebrations" :key="i" class="min-w-0">
              <Link :href="`/people/${c.person_id}`" class="group flex items-start gap-3 py-2">
                <PersonAvatar :name="c.title" :src="c.avatar_url || undefined" :size="12" :img-class="c.kind === 'memorial' ? 'grayscale' : ''" fallback-class="bg-surface-100 text-surface-500 font-semibold" />
                <span class="min-w-0">
                  <span class="block font-semibold leading-snug text-surface-900 group-hover:underline line-clamp-2">{{ c.title }}</span>
                  <span class="block text-sm" :class="c.days_until === 0 ? 'text-brand-700 font-medium' : 'text-surface-500'">{{ c.sub }}</span>
                </span>
              </Link>
            </li>
          </ul>
        </section>

        <!-- ============ Notifications push (seulement si l'appareil peut en recevoir) ============ -->
        <PushPromptCard />

        <!-- ============ Bien démarrer (masquable par personne) ============ -->
        <section v-if="guideVisible" class="leaf flex flex-col sm:flex-row sm:items-center gap-4 sm:gap-8">
          <div class="flex-1 min-w-0">
            <h2 class="font-semibold text-surface-900">{{ $t('Bien démarrer avec MemoryLane') }}</h2>
            <p class="text-sm text-surface-600 mt-0.5">
              {{ $t('Importer vos photos, créer des albums, identifier les visages, partager avec vos proches — le guide pas à pas.') }}
            </p>
          </div>
          <div class="flex items-center gap-2 shrink-0">
            <Link href="/guide" class="btn-secondary min-h-11">{{ $t('Ouvrir le guide') }}</Link>
            <button type="button" class="btn-ghost min-h-11" @click="hideGuide">{{ $t('Ne plus afficher') }}</button>
          </div>
        </section>

        <!-- ============ Accès rapide (ordinateur ; sur téléphone la barre d'onglets suffit) ============ -->
        <nav class="hidden sm:flex flex-wrap gap-x-10 gap-y-2 leaf font-display text-lg font-semibold text-surface-900" :aria-label="$t('Accès rapide')">
          <Link href="/media/upload" class="hover:underline underline-offset-4">{{ $t('Ajouter des photos') }}</Link>
          <Link href="/media" class="hover:underline underline-offset-4">{{ $t('Mes photos') }}</Link>
          <Link href="/recaps" class="hover:underline underline-offset-4">{{ $t('Récaps') }}</Link>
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
  personOfTheWeek: {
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
  new Date().toLocaleDateString(intlLocale(), { weekday: 'long', day: 'numeric', month: 'long' })
);

// Phrase de la personne de la semaine : cercle famille / amis, et année de la
// photo la plus ancienne quand elle est connue.
const personOfTheWeekLine = computed(() => {
  const p = props.personOfTheWeek;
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
// années tant qu'il reste de la place ; sans souvenir, ceux de la personne de la semaine.
const TILTS = [-1.4, 1, -0.6];
const PRINTS = 3;
const srcOf = (m) => conversionUrl(m, 'medium') || thumbnailUrl(m);
const prints = computed(() => {
  const groups = props.onThisDay;
  if (!groups.length) {
    return (props.personOfTheWeek?.photos ?? []).filter(srcOf).slice(0, PRINTS)
      .map((m) => ({ media: m, src: srcOf(m), href: `/media/${m.id}`, caption: m.taken_at ? String(m.taken_at).slice(0, 4) : '' }));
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
