<template>
  <div ref="rootEl" class="relative w-full" :class="{ 'max-w-xs': !fullWidth }">
    <div class="relative">
      <div class="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none">
        <svg class="h-4 w-4 text-surface-400" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
          <path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
        </svg>
      </div>
      <input
        ref="inputEl"
        v-model="query"
        type="search"
        :aria-label="$t('Rechercher')"
        :placeholder="$t('Rechercher…')"
        class="w-full pl-9 pr-3 py-2 xl:py-1.5 text-base xl:text-sm border border-surface-200 rounded-full bg-surface-50
               placeholder-surface-400 text-surface-900
               focus:bg-white focus:border-brand-500 focus:ring-2 focus:ring-brand-500/20 focus:outline-hidden
               transition-colors"
        @focus="query.length >= 2 && (isOpen = true)"
        @keydown.escape="isOpen = false"
        @keydown.enter.prevent="openFirstResult"
      />
    </div>

    <!-- Résultats -->
    <div
      v-if="isOpen"
      class="absolute right-0 mt-2 max-w-[calc(100vw-2rem)] bg-white rounded-xl shadow-warm-lg border border-surface-200 py-2 z-50 max-h-[70vh] overflow-y-auto"
      :class="fullWidth ? 'w-full' : 'w-96'"
    >
      <div v-if="loading" class="px-4 py-3 text-sm text-surface-400">{{ $t('Recherche…') }}</div>

      <template v-else-if="hasResults">
        <!-- Lieu : tous ses albums, sur la carte -->
        <button
          v-for="place in results.places"
          :key="`place-${place.query}`"
          class="w-full px-4 py-2.5 text-left hover:bg-surface-50 transition flex items-center gap-3"
          @click="go(`/map?lieu=${encodeURIComponent(place.query)}`)"
        >
          <span class="w-7 h-7 shrink-0 rounded-full bg-brand-100 text-brand-800 dark:bg-brand-500/15 dark:text-brand-300 flex items-center justify-center" aria-hidden="true">
            <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24"><path d="M12 21s7-6.3 7-11.5a7 7 0 10-14 0C5 14.7 12 21 12 21z" /><circle cx="12" cy="9.5" r="2.5" /></svg>
          </span>
          <span class="min-w-0">
            <span class="text-sm font-semibold text-surface-900 block truncate">{{ place.names }}</span>
            <span class="text-xs text-surface-500 block">{{ $tc('Voir l’album sur la carte|Voir les :count albums sur la carte', place.count) }}</span>
          </span>
        </button>

        <!-- Personnes -->
        <div v-if="results.people.length > 0">
          <p class="px-4 pt-2 pb-1 text-xs font-semibold uppercase tracking-wider text-surface-400">{{ $t('Personnes') }}</p>
          <button
            v-for="person in results.people"
            :key="`person-${person.id}`"
            @click="go(`/people/${person.id}`)"
            class="w-full px-4 py-2 text-left hover:bg-surface-50 transition flex items-center gap-3"
          >
            <PersonAvatar :person="person" :size="7" />
            <span class="min-w-0">
              <span class="text-sm text-surface-900 block truncate">{{ person.name }}</span>
              <span v-if="person.born_as || person.years" class="text-xs text-surface-500 block truncate">{{ [person.born_as && $t('Nom de naissance : :name', { name: person.born_as }), person.years].filter(Boolean).join(' · ') }}</span>
            </span>
          </button>
        </div>

        <!-- Albums -->
        <div v-if="results.albums.length > 0">
          <p class="px-4 pt-2 pb-1 text-xs font-semibold uppercase tracking-wider text-surface-400">{{ $t('Albums') }}</p>
          <button
            v-for="album in results.albums"
            :key="`album-${album.id}`"
            @click="go(`/albums/${album.id}`)"
            class="w-full px-4 py-2 text-left hover:bg-surface-50 transition"
          >
            <span class="text-sm font-display font-semibold text-surface-900 block truncate">{{ album.name }}</span>
            <span v-if="album.description" class="text-xs text-surface-500 block truncate">{{ album.description }}</span>
          </button>
        </div>

        <!-- Histoires -->
        <div v-if="results.stories.length > 0">
          <p class="px-4 pt-2 pb-1 text-xs font-semibold uppercase tracking-wider text-surface-400">{{ $t('Histoires') }}</p>
          <button
            v-for="story in results.stories"
            :key="`story-${story.id}`"
            @click="go(`/stories/${story.id}`)"
            class="w-full px-4 py-2 text-left hover:bg-surface-50 transition"
          >
            <span class="text-sm font-display font-semibold text-surface-900 block truncate">{{ story.title }}</span>
            <span v-if="story.summary" class="text-xs text-surface-500 block truncate">{{ story.summary }}</span>
          </button>
        </div>

        <!-- Tags -->
        <div v-if="results.tags.length > 0">
          <p class="px-4 pt-2 pb-1 text-xs font-semibold uppercase tracking-wider text-surface-400">{{ $t('Tags') }}</p>
          <button
            v-for="tag in results.tags"
            :key="`tag-${tag.id}`"
            @click="go(`/media?tags[]=${tag.id}`)"
            class="w-full px-4 py-2 text-left hover:bg-surface-50 transition flex items-center gap-2"
          >
            <span class="w-3 h-3 rounded-full shrink-0" :style="{ backgroundColor: tag.color || '#0D9488' }"></span>
            <span class="text-sm text-surface-900 truncate">{{ tag.name }}</span>
          </button>
        </div>

        <!-- Médias -->
        <div v-if="results.media.length > 0">
          <p class="px-4 pt-2 pb-1 text-xs font-semibold uppercase tracking-wider text-surface-400">{{ $t('Médias') }}</p>
          <button
            v-for="media in results.media"
            :key="`media-${media.id}`"
            @click="go(`/media/${media.id}`)"
            class="w-full px-4 py-2 text-left hover:bg-surface-50 transition flex items-center gap-3"
          >
            <img
              v-if="media.thumbnail_url"
              :src="media.thumbnail_url"
              class="w-9 h-9 rounded-md object-cover shrink-0 bg-surface-100"
              alt=""
              loading="lazy"
            />
            <span class="min-w-0">
              <span class="text-sm text-surface-900 block truncate">{{ media.title || media.original_name }}</span>
              <span class="text-xs text-surface-400 capitalize">{{ typeLabel(media.type) }}</span>
            </span>
          </button>
        </div>

        <!-- Le mot n'est pas dans le nom : on montre où il apparaît -->
        <div v-if="results.mentions.length > 0">
          <p class="px-4 pt-2 pb-1 text-xs font-semibold uppercase tracking-wider text-surface-400">{{ $t('Mentionné dans') }}</p>
          <button
            v-for="m in results.mentions"
            :key="m.url"
            class="w-full px-4 py-2 text-left hover:bg-surface-50 transition"
            @click="go(m.url)"
          >
            <span class="text-sm text-surface-900 block truncate">{{ m.title }}</span>
            <span class="text-xs text-surface-500 block line-clamp-2">{{ m.excerpt }}</span>
          </button>
        </div>
      </template>

      <div v-else-if="failed" class="px-4 py-3 text-sm text-red-600 dark:text-red-400" role="alert">
        {{ $t('La recherche ne répond pas. Réessayez dans un instant.') }}
      </div>

      <div v-else class="px-4 py-3 text-sm text-surface-500">
        {{ $t('Aucun résultat pour « :query »', { query }) }}
      </div>
    </div>
  </div>
</template>

<script setup>
import { ref, computed, watch, onMounted, onBeforeUnmount } from 'vue';
import { router } from '@inertiajs/vue3';
import axios from 'axios';
import PersonAvatar from '@/Components/PersonAvatar.vue';
import { t } from '@/i18n';

const props = defineProps({
  // Panneau de recherche mobile : occupe toute la largeur disponible.
  fullWidth: { type: Boolean, default: false },
  // Focus immédiat (panneau ouvert d'un toucher sur la loupe).
  autofocus: { type: Boolean, default: false },
});

const rootEl = ref(null);
const inputEl = ref(null);
const query = ref('');
const isOpen = ref(false);
const loading = ref(false);
const emptyResults = () => ({ media: [], people: [], places: [], albums: [], stories: [], tags: [], mentions: [] });
const failed = ref(false);
const results = ref(emptyResults());

let debounceTimer = null;
let lastRequestId = 0;
// Requête à laquelle répondent les résultats affichés : Entrée pressée avant
// la réponse attend celle-ci (sinon on ouvrait un résultat de la frappe d'avant).
let resultsFor = '';
let openWhenReady = false;

const hasResults = computed(() =>
  results.value.media.length > 0
  || results.value.people.length > 0
  || results.value.albums.length > 0
  || results.value.stories.length > 0
  || results.value.places.length > 0
  || results.value.tags.length > 0
  || results.value.mentions.length > 0
);

const typeLabel = (type) => ({ photo: t('photo'), video: t('vidéo'), document: t('document') }[type] || type);

const search = async () => {
  const q = query.value.trim();
  if (q.length < 2) {
    isOpen.value = false;
    return;
  }

  loading.value = true;
  isOpen.value = true;
  const requestId = ++lastRequestId;

  try {
    const { data } = await axios.get('/search', { params: { q } });
    // Ignore les réponses obsolètes (frappe rapide)
    if (requestId === lastRequestId) {
      results.value = { ...emptyResults(), ...data };
      failed.value = false;
      resultsFor = q;
    }
  } catch (error) {
    if (requestId === lastRequestId) {
      results.value = emptyResults();
      failed.value = true;
      openWhenReady = false;
    }
  } finally {
    if (requestId === lastRequestId) {
      loading.value = false;
      if (openWhenReady) openFirstResult();
    }
  }
};

watch(query, () => {
  openWhenReady = false;
  if (debounceTimer) clearTimeout(debounceTimer);
  debounceTimer = setTimeout(search, 250);
});

const go = (url) => {
  isOpen.value = false;
  query.value = '';
  router.visit(url);
};

const openFirstResult = () => {
  const q = query.value.trim();
  if (q.length < 2) return;
  if (resultsFor !== q) {
    if (!openWhenReady) { openWhenReady = true; clearTimeout(debounceTimer); search(); }
    return;
  }
  openWhenReady = false;
  const r = results.value;
  const first =
    (r.places[0] && `/map?lieu=${encodeURIComponent(r.places[0].query)}`)
    || (r.people[0] && `/people/${r.people[0].id}`)
    || (r.albums[0] && `/albums/${r.albums[0].id}`)
    || (r.stories[0] && `/stories/${r.stories[0].id}`)
    || (r.tags[0] && `/media?tags[]=${r.tags[0].id}`)
    || (r.media[0] && `/media/${r.media[0].id}`)
    || r.mentions[0]?.url;
  if (first) go(first);
};

const handleClickOutside = (e) => {
  if (rootEl.value && !rootEl.value.contains(e.target)) {
    isOpen.value = false;
  }
};

// Ctrl+K / Cmd+K : focus sur la recherche
const handleShortcut = (e) => {
  if ((e.ctrlKey || e.metaKey) && e.key === 'k') {
    e.preventDefault();
    inputEl.value?.focus();
  }
};

onMounted(() => {
  document.addEventListener('click', handleClickOutside);
  document.addEventListener('keydown', handleShortcut);
  if (props.autofocus) inputEl.value?.focus();
});

onBeforeUnmount(() => {
  document.removeEventListener('click', handleClickOutside);
  document.removeEventListener('keydown', handleShortcut);
  if (debounceTimer) clearTimeout(debounceTimer);
});
</script>
