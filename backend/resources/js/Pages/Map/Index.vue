<template>
  <Head :title="$t('Carte')" />
  <AppLayout :title="$t('Carte')">
    <PeopleSegments />
    <div class="app-viewport flex relative">
      <!-- Ordinateur : la vue choisie, ses réglages et sa liste. -->
      <aside class="hidden lg:flex flex-col w-[380px] shrink-0 bg-white border-r border-surface-200">
        <div class="shrink-0 p-4 pb-3 flex flex-col gap-3">
          <MapViewSwitcher :model-value="view" :friends="isFriends" class="bg-surface-100" @update:model-value="show" />
          <MapSearch v-if="docked && view === 'albums'" :albums="albums" @album="onSearchAlbum" @place="onSearchPlace" />
        </div>
        <div class="flex-1 min-h-0 overflow-y-auto px-4 pb-6 pt-1">
          <template v-if="docked && view === 'home'">
            <h1 class="text-display text-[22px] leading-7 text-surface-900">{{ isFriends ? $t('Où vivent mes amis') : $t('Où vit la famille') }}</h1>
            <p class="mt-2 text-sm text-surface-600">{{ homeText }}</p>
          </template>
          <template v-else-if="docked && view === 'time'">
            <h1 class="text-display text-[22px] leading-7 text-surface-900">{{ $t('La famille dans le temps') }}</h1>
            <p class="mt-2 text-sm text-surface-600">{{ $t('Naissances, mariages, maisons successives et voyages. Lancez la lecture et regardez la famille se déplacer, année après année.') }}</p>
          </template>
          <!-- Les vues « Albums » et « Origines » y posent leur contenu. -->
          <div id="map-panel"></div>
        </div>
      </aside>

      <!-- `isolate` confine les z-index de Leaflet (400 à 1000) : fenêtres et
           menus restent au-dessus de la carte. -->
      <div class="ml-map flex-1 min-w-0 relative isolate overflow-hidden">
        <div ref="mapContainer" class="w-full h-full"></div>

        <template v-if="leafletMap">
          <AlbumsMapLayer
            v-if="view === 'albums'"
            ref="albumsLayer"
            :map="leafletMap"
            :albums="albums"
            :docked="docked"
            :loaded="loaded"
            :place="searchedPlace"
            :unplaced-count="unplaced.length"
            @search="searchOpen = true"
            @unplaced="unplacedOpen = true"
          />
          <FamilyTimelinePlayer
            v-else-if="view === 'time'"
            :key="`${timeFocus}|${timeTrips}`"
            :map="leafletMap"
            :focus="timeFocus"
            :trips="timeTrips"
            @update:focus="timeFocus = $event; syncUrl()"
            @update:trips="setTimeTrips"
            @close="show('albums')"
          />
          <AncestryMapLayer
            v-else-if="view === 'origins'"
            :map="leafletMap"
            :docked="docked"
            :initial-branch="originsBranch"
            :initial-side="originsSide"
            @update:branch="originsBranch = $event; syncUrl()"
            @update:side="originsSide = $event; syncUrl()"
            @close="show('albums')"
          />
          <div v-else-if="!docked" class="absolute inset-x-0 bottom-0 z-[1000] px-4 pt-4 pb-10 sm:pb-5 rounded-t-[20px] bg-page shadow-[0_-4px_16px_rgba(28,25,23,.14)]">
            <h1 class="text-display text-lg text-surface-900">{{ isFriends ? $t('Où vivent mes amis') : $t('Où vit la famille') }}</h1>
            <p class="mt-1 text-sm text-surface-600">{{ homeText }}</p>
          </div>
        </template>

        <!-- Téléphone et tablette : les vues, en haut de la carte. -->
        <div v-if="!docked" class="absolute top-2.5 inset-x-3 z-[1001] flex justify-center pointer-events-none">
          <MapViewSwitcher :model-value="view" :friends="isFriends" class="pointer-events-auto w-full max-w-md bg-white shadow-warm-md" @update:model-value="show" />
        </div>
      </div>
    </div>

    <BottomSheet :open="searchOpen" :title="$t('Chercher sur la carte')" @close="searchOpen = false">
      <MapSearch class="min-h-[45vh]" :albums="albums" autofocus @album="onSearchAlbum" @place="onSearchPlace" />
    </BottomSheet>

    <UnplacedAlbums v-if="unplacedOpen" :albums="unplaced" @close="unplacedOpen = false" @placed="loadAlbums" />
  </AppLayout>
</template>

<script setup>
import { ref, shallowRef, markRaw, computed, nextTick, onMounted, onUnmounted } from 'vue';
import { Head, usePage } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import PeopleSegments from '@/Components/PeopleSegments.vue';
import BottomSheet from '@/Components/BottomSheet.vue';
import MapViewSwitcher from '@/Components/Map/MapViewSwitcher.vue';
import MapSearch from '@/Components/Map/MapSearch.vue';
import AlbumsMapLayer from '@/Components/Map/AlbumsMapLayer.vue';
import UnplacedAlbums from '@/Components/Map/UnplacedAlbums.vue';
import AncestryMapLayer from '@/Components/AncestryMapLayer.vue';
import FamilyTimelinePlayer from '@/Components/FamilyTimelinePlayer.vue';
import { useCircle } from '@/Composables/useCircle';
import { useToast } from '@/Composables/useToast';
import { formatPartialDate } from '@/utils/format';
import { splitCore } from '@/utils/mapClusters';
import { escapeHtml } from '@/utils/html';
import { apiError } from '@/utils/apiError';
import { t, tc } from '@/i18n';
import L from '@/utils/leafletHeat';
import 'leaflet/dist/leaflet.css';
import axios from 'axios';

const { isFriends } = useCircle();
const toast = useToast();

// ------------------------------------------------------------------- vues
// Une seule vue à la fois : « albums », « home » (où l'on vit), « time »
// (dans le temps), « origins » (mes origines). L'adresse la reflète ; les
// liens ?temps=1 et ?origines=1 (lettres, fiches) restent valables.

const TRIPS_KEY = 'ml-timeline-trips';
const params = new URL(usePage().url, window.location.origin).searchParams;
const view = ref(startView());
const timeFocus = ref(params.get('proches') || null);
const timeTrips = ref(params.has('voyages') ? params.get('voyages') !== '0' : readTripsPreference());
const originsBranch = ref(params.get('branche') || null);
const originsSide = ref(params.get('cote') || null);
const searchedPlace = ref(params.get('lieu') || null); // venu de la recherche générale

function startView() {
  if (!isFriends.value && params.has('temps')) return 'time';
  if (!isFriends.value && params.has('origines')) return 'origins';
  return params.get('vue') === 'habiter' ? 'home' : 'albums';
}
function readTripsPreference() {
  try { return localStorage.getItem(TRIPS_KEY) !== '0'; } catch { return true; }
}
function setTimeTrips(value) {
  timeTrips.value = value;
  try { localStorage.setItem(TRIPS_KEY, value ? '1' : '0'); } catch { /* stockage indisponible : vaut pour la visite */ }
  syncUrl();
}

function show(next) {
  if (next === view.value || !map) return;
  if (view.value === 'home') hideHomes();
  searchMarker?.remove();
  searchMarker = null;
  map.stop();
  searchedPlace.value = null;
  view.value = next;
  if (next === 'home') showHomes();
  syncUrl();
}

// Copiée, l'adresse rouvre la même vue.
function syncUrl() {
  const url = new URL(window.location.href);
  for (const key of ['lieu', 'point', 'vue', 'temps', 'proches', 'voyages', 'origines', 'branche', 'cote']) url.searchParams.delete(key);
  const q = url.searchParams;
  if (view.value === 'home') q.set('vue', 'habiter');
  if (view.value === 'time') {
    q.set('temps', '1');
    if (timeFocus.value) q.set('proches', timeFocus.value);
    if (!timeTrips.value) q.set('voyages', '0');
  }
  if (view.value === 'origins') {
    q.set('origines', '1');
    if (originsSide.value) q.set('cote', originsSide.value);
    if (originsBranch.value) q.set('branche', originsBranch.value);
  }
  window.history.replaceState(window.history.state, '', url);
}

// ------------------------------------------------------------------- carte

const mapContainer = ref(null);
const leafletMap = shallowRef(null);
let map = null;

// Colonne à gauche dès 1024 px ; en dessous, tout est posé sur la carte.
const wide = window.matchMedia('(min-width: 1024px)');
const docked = ref(wide.matches);
const onWide = () => { docked.value = wide.matches; map?.invalidateSize({ animate: false }); };

onMounted(async () => {
  map = L.map(mapContainer.value, { zoomControl: false, zoomSnap: 0.25, wheelPxPerZoomLevel: 90 }).setView([46.6, 1.9], 5.5);
  L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
    attribution: '© <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors',
    maxZoom: 19,
  }).addTo(map);
  // Au doigt on pince : les boutons ne servent qu'à la souris.
  if (window.matchMedia('(any-hover: hover)').matches) L.control.zoom({ position: 'topright' }).addTo(map);
  wide.addEventListener('change', onWide);
  leafletMap.value = markRaw(map);
  if (view.value === 'home') showHomes();
  await loadAlbums();
  // Depuis une photo : son lieu exact.
  const [lat, lng] = (params.get('point') || '').split(',').map(Number);
  if (map && params.get('point') && Number.isFinite(lat) && Number.isFinite(lng)) {
    await nextTick();
    onSearchPlace({ lat, lng, label: t('La photo') });
  }
});

onUnmounted(() => {
  wide.removeEventListener('change', onWide);
  // Les chargements encore en route voient la carte disparue et s'arrêtent.
  map?.remove();
  map = null;
});

// ------------------------------------------------------------------ albums

const albums = ref([]);
const unplaced = ref([]);
const loaded = ref(false);
const albumsLayer = ref(null);
const searchOpen = ref(false);
const unplacedOpen = ref(false);

function whenOf(a) {
  if (!a.last_at) return '';
  const [from, to] = [a.first_at || a.last_at, a.last_at];
  if (from.slice(0, 7) === to.slice(0, 7)) return formatPartialDate(to, 'month');
  return from.slice(0, 4) === to.slice(0, 4) ? to.slice(0, 4) : `${from.slice(0, 4)} – ${to.slice(0, 4)}`;
}
const toItem = (a) => {
  const when = whenOf(a);
  return {
    id: a.id,
    title: a.name,
    when,
    sub: [tc(':count photo|:count photos', a.media_count), when].filter(Boolean).join(' · '),
    thumb: a.thumbnail_url,
    href: `/albums/${encodeURIComponent(a.id)}`,
    lat: Number(a.latitude),
    lng: Number(a.longitude),
    place: a.place || null,
  };
};

async function loadAlbums() {
  try {
    const { data } = await axios.get('/map/media');
    if (!map) return;
    albums.value = (data.albums || []).map(toItem);
    unplaced.value = (data.unplaced || []).map(toItem);
    loaded.value = true;
  } catch (error) {
    if (!map) return;
    loaded.value = true;
    toast.error(apiError(error, t('Impossible de charger les albums de la carte. Réessayez dans un instant.')));
  }
}

let searchMarker = null;
function onSearchAlbum(album) {
  searchOpen.value = false;
  albumsLayer.value?.focusAlbum(album.id);
}
function onSearchPlace(place) {
  searchOpen.value = false;
  searchMarker?.remove();
  searchMarker = L.marker([place.lat, place.lng], {
    keyboard: false,
    icon: L.divIcon({
      className: '',
      html: '<div style="width:18px;height:18px;border-radius:50% 50% 50% 0;background:#dc2626;border:2px solid #fff;transform:rotate(-45deg);box-shadow:0 1px 4px rgba(0,0,0,.4)"></div>',
      iconSize: [18, 18],
      iconAnchor: [9, 22],
    }),
  }).bindTooltip(escapeHtml(place.label.split(',')[0]), { direction: 'top', offset: [0, -20] }).addTo(map);
  albumsLayer.value?.focusPlace(place.lat, place.lng);
}

// ------------------------------------------------------------- où l'on vit
// Points déjà arrondis (~1 km) et anonymes : les adresses exactes ne quittent
// pas le serveur. Le calque est recréé à chaque fois (leaflet.heat ne se
// réaffiche pas correctement une fois retiré).

let heatLayer = null;
const homePoints = ref(null);
const homeText = computed(() => {
  if (homePoints.value && !homePoints.value.length) return t('Aucune adresse connue pour l’instant.');
  return t('Les zones chaudes montrent où l’on habite. Positions approximatives (~1 km), jamais les adresses exactes.');
});

async function showHomes() {
  if (!homePoints.value) {
    try {
      const { data } = await axios.get('/map/heatmap');
      homePoints.value = (data.points || []).map((p) => p.map(Number));
    } catch (error) {
      toast.error(apiError(error, t("Impossible d'afficher cette couche de la carte.")));
      return;
    }
  }
  if (!map || view.value !== 'home' || !homePoints.value.length) return;
  hideHomes();
  // Poids = nombre de foyers. Réglé pour de faibles densités : un foyer isolé
  // reste visible au niveau du pays (maxZoom bas, max 1,5).
  heatLayer = L.heatLayer(homePoints.value, { radius: 45, blur: 25, maxZoom: 6, max: 1.5, minOpacity: 0.35 }).addTo(map);
  const { core } = splitCore(homePoints.value.map(([lat, lng]) => ({ lat, lng })));
  map.fitBounds(core.map((p) => [p.lat, p.lng]), {
    paddingTopLeft: [50, docked.value ? 50 : 100],
    paddingBottomRight: [50, docked.value ? 50 : 170],
    maxZoom: 9,
  });
}
function hideHomes() {
  heatLayer?.remove();
  heatLayer = null;
}
</script>

<style>
/* Le crédit OpenStreetMap (obligatoire) reste au-dessus de la bande du bas. */
.ml-map .leaflet-bottom { margin-bottom: var(--ml-map-bottom, 0px); }
@media (max-width: 639px) { .ml-map .leaflet-bottom { margin-bottom: var(--ml-map-bottom, 1.75rem); } }
/* Zoom fractionnaire : tuiles un rien plus larges, sinon des filets
   apparaissent entre elles ; sans le mélange de Leaflet, qui éclaircirait
   leur recouvrement. */
.ml-map .leaflet-tile-pane img.leaflet-tile { width: 256.6px !important; height: 256.6px !important; mix-blend-mode: normal !important; }
/* Mode sombre : fond adouci (« Dans le temps » et « Origines » ont le leur). */
[data-theme='dark'] .ml-map .leaflet-container:not(.ml-time-travel) .leaflet-tile-pane { filter: brightness(.78) saturate(.75); }
.ml-map .leaflet-top.leaflet-right { margin: 8px 8px 0 0; }
.ml-map .leaflet-control-zoom a { width: 40px; height: 40px; line-height: 40px; font-size: 20px; }
</style>
