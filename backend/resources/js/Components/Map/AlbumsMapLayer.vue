<template>
  <!-- Vue « Albums » : des ronds chiffrés sur la carte, et la même chose en
       liste. Ordinateur : la liste est dans la colonne (#map-panel) ;
       téléphone et tablette : une bande de fiches en bas, qu'on fait glisser. -->
  <Teleport v-if="docked" to="#map-panel">
    <div class="flex flex-col gap-4">
      <div class="flex items-center justify-between gap-3">
        <h1 class="text-display text-[22px] leading-7 text-surface-900">{{ title }}</h1>
        <button v-if="action" type="button" class="ml-map-pill" @click="action.run">{{ action.label }}</button>
      </div>

      <p v-if="!items.length" class="text-sm text-surface-600">{{ emptyText }}</p>

      <section v-for="g in sections" :key="g.key" class="flex flex-col gap-2">
        <h2>
          <button type="button" class="text-[13px] font-semibold text-surface-600 hover:text-surface-900 hover:underline" @click="openGroup(g)">{{ g.title }} · {{ g.items.length }}</button>
        </h2>
        <Link
          v-for="a in g.shown"
          :key="a.id"
          :href="a.href"
          :data-album="a.id"
          class="flex items-center gap-3 p-2 rounded-2xl border transition-colors"
          :class="a.id === selectedId ? 'border-brand-600 bg-brand-50 dark:bg-brand-500/10' : 'border-surface-200 hover:border-surface-300 hover:bg-surface-50'"
          @mouseenter="hoveredId = a.id"
          @mouseleave="hoveredId = null"
          @focus="hoveredId = a.id"
          @blur="hoveredId = null"
        >
          <span class="w-16 h-16 rounded-xl bg-surface-200 overflow-hidden shrink-0"><img v-if="a.thumb" :src="a.thumb" alt="" class="w-full h-full object-cover" loading="lazy" /></span>
          <span class="min-w-0">
            <span class="block text-[15px] leading-snug font-semibold text-surface-900 line-clamp-2">{{ a.title }}</span>
            <span class="block text-[13px] text-surface-600 truncate">{{ a.sub }}</span>
          </span>
        </Link>
        <button v-if="g.items.length > g.shown.length" type="button" class="self-start h-8 text-sm font-semibold text-brand-700 dark:text-brand-300 hover:underline" @click="expanded.add(g.key)">
          {{ $tc('Voir l’autre|Voir les :count autres', g.items.length - g.shown.length) }}
        </button>
      </section>

      <button v-if="unplacedCount" type="button" class="w-full rounded-2xl border border-dashed border-surface-400 px-4 py-3 text-left hover:bg-surface-50" @click="$emit('unplaced')">
        <span class="block text-sm font-semibold text-surface-900">{{ unplacedText }}</span>
        <span class="block text-sm text-brand-700 dark:text-brand-300 font-semibold">{{ $t('Les placer sur la carte') }}</span>
      </button>
    </div>
  </Teleport>

  <div v-else ref="panel" class="ml-map-sheet absolute inset-x-0 bottom-0 z-[1000] pt-3 pb-9 sm:pb-4 rounded-t-[20px] bg-page shadow-[0_-4px_16px_rgba(28,25,23,.14)]">
    <div class="px-4 flex items-center gap-2">
      <h1 class="flex-1 min-w-0 truncate text-display text-lg text-surface-900">{{ title }}</h1>
      <button v-if="action" type="button" class="ml-map-pill" @click="action.run">{{ action.label }}</button>
      <button type="button" class="w-10 h-10 -mr-1.5 shrink-0 rounded-full flex items-center justify-center text-surface-700 hover:bg-surface-100" :aria-label="$t('Chercher un lieu ou un album')" @click="$emit('search')">
        <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" d="M21 21l-5-5m2-5a7 7 0 11-14 0 7 7 0 0114 0z" /></svg>
      </button>
    </div>

    <p v-if="!items.length" class="px-4 pt-1 pb-2 text-sm text-surface-600">{{ emptyText }}</p>

    <div ref="strip" class="mt-2 flex gap-2.5 overflow-x-auto snap-x snap-mandatory scroll-px-4 px-4 [scrollbar-width:none] overscroll-x-contain" @scroll.passive="onStripScroll">
      <Link
        v-for="a in listed"
        :key="a.id"
        :href="a.href"
        :data-album="a.id"
        class="snap-start shrink-0 w-[270px] h-[92px] flex items-center gap-3 p-2 rounded-2xl border-2 bg-white transition-colors"
        :class="a.id === selectedId ? 'border-brand-600' : 'border-surface-200'"
      >
        <span class="w-[72px] h-[72px] rounded-xl bg-surface-200 overflow-hidden shrink-0"><img v-if="a.thumb" :src="a.thumb" alt="" class="w-full h-full object-cover" loading="lazy" /></span>
        <span class="min-w-0">
          <span class="block text-[15px] leading-[19px] font-bold text-surface-900 line-clamp-2">{{ a.title }}</span>
          <span v-if="a.shortPlace" class="block text-[13px] text-surface-600 truncate">{{ a.shortPlace }}</span>
          <span class="block text-[13px] text-surface-600 truncate">{{ a.sub }}</span>
        </span>
      </Link>
      <p v-if="items.length && !listed.length" class="h-[92px] flex items-center text-sm text-surface-600">{{ $t('Déplacez la carte, ou touchez « :action ».', { action: $t('Recentrer') }) }}</p>
      <button v-if="unplacedCount" type="button" class="snap-start shrink-0 w-[200px] h-[92px] rounded-2xl border-2 border-dashed border-surface-400 px-4 text-left" @click="$emit('unplaced')">
        <span class="block text-sm font-semibold text-surface-900">{{ unplacedText }}</span>
        <span class="block text-sm text-brand-700 dark:text-brand-300 font-semibold">{{ $t('Les placer') }}</span>
      </button>
    </div>
  </div>
</template>

<script setup>
import { ref, reactive, computed, watch, nextTick, onMounted, onBeforeUnmount } from 'vue';
import { Link } from '@inertiajs/vue3';
import L from '@/utils/leafletHeat';
import { clusterItems, clusterSize, placeOf, shortPlace, splitCore, visibleLabels, SINGLE_SIZE } from '@/utils/mapClusters';
import { escapeHtml } from '@/utils/html';
import { t, tc } from '@/i18n';

const props = defineProps({
  map: { type: Object, required: true },
  // { id, title, sub, thumb, href, lat, lng, place }, du plus récent au plus ancien.
  albums: { type: Array, required: true },
  docked: { type: Boolean, default: false },
  unplacedCount: { type: Number, default: 0 },
  loaded: { type: Boolean, default: false },
});
defineEmits(['search', 'unplaced']);

const SECTION_SIZE = 3;
const MAX_ZOOM = 15; // au-delà, des albums encore groupés sont au même endroit

const reduceMotion = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches ?? false;
const items = computed(() => props.albums.map((a) => ({ ...a, shortPlace: shortPlace(a.place) })));
// Cadrage d'ouverture : la zone principale. Sur téléphone, on resserre encore
// (les quelques albums les plus excentrés sortent de l'écran, sinon tout le
// reste ne forme qu'un seul rond) ; ils sont comptés dans « ailleurs ».
const TRIM = 0.07;
const homeItems = computed(() => {
  const { core } = splitCore(items.value);
  if (props.docked || core.length < 12) return core;
  const range = (values) => {
    const v = [...values].sort((a, b) => a - b);
    return [v[Math.floor((v.length - 1) * TRIM)], v[Math.ceil((v.length - 1) * (1 - TRIM))]];
  };
  const [s, n] = range(core.map((a) => a.lat));
  const [w, e] = range(core.map((a) => a.lng));
  return core.filter((a) => a.lat >= s && a.lat <= n && a.lng >= w && a.lng <= e);
});
const elsewhere = computed(() => items.value.filter((a) => !visibleIds.value.has(a.id)));

const groups = ref([]);           // regroupements au zoom du moment (toute la carte)
const visibleIds = ref(new Set()); // albums dans la partie visible
const scope = ref(null);          // { title, ids } : un endroit précis, ou « ailleurs »
const atHome = ref(true);         // la carte est sur son cadrage d'ouverture
const selectedId = ref(null);
const hoveredId = ref(null);
const expanded = reactive(new Set());

const listed = computed(() => (scope.value
  ? items.value.filter((a) => scope.value.ids.has(a.id))
  : items.value.filter((a) => visibleIds.value.has(a.id))));

const groupTitle = (list) => {
  const { name, several } = placeOf(list);
  if (!name) return t('Autres lieux');
  return several ? t(':place et alentours', { place: name }) : name;
};
const title = computed(() => {
  if (scope.value) return scope.value.title;
  return tc(':count album ici|:count albums ici', listed.value.length);
});
const sections = computed(() => {
  const inList = new Set(listed.value.map((a) => a.id));
  return groups.value.map((g) => {
    const list = items.value.filter((a) => inList.has(a.id) && g.ids.has(a.id));
    const open = expanded.has(g.key) || list.length <= SECTION_SIZE + 1;
    let shown = open ? list : list.slice(0, SECTION_SIZE);
    // L'album choisi sur la carte est toujours visible dans la liste.
    const chosen = list.find((a) => a.id === selectedId.value);
    if (chosen && !shown.includes(chosen)) shown = [chosen, ...shown.slice(0, SECTION_SIZE - 1)];
    return { ...g, title: groupTitle(list), items: list, shown };
  }).filter((g) => g.items.length);
});

const action = computed(() => {
  if (!items.value.length) return null;
  if (!atHome.value || scope.value) return { label: t('Recentrer'), run: goHome };
  const far = elsewhere.value.length;
  return far ? { label: t('+ :count ailleurs', { count: far }), run: goFar } : null;
});
const unplacedText = computed(() => tc(':count album sans lieu|:count albums sans lieu', props.unplacedCount));
const emptyText = computed(() => (props.loaded ? t('Aucun album n’a encore de lieu.') : t('Chargement des albums…')));

// ------------------------------------------------------------------ cadrage

const panel = ref(null);
const strip = ref(null);
let stripLocked = 0; // défilement dû à la page : ne change pas la fiche choisie
const panelHeight = () => (props.docked ? 0 : panel.value?.offsetHeight ?? 0);
const padding = () => (props.docked
  ? { paddingTopLeft: [70, 70], paddingBottomRight: [70, 70] }
  : { paddingTopLeft: [58, 100], paddingBottomRight: [58, panelHeight() + 68] });

// Mouvement demandé par la page (et non par le doigt) : la sélection et la
// liste en cours survivent au déplacement.
let driven = false;
let drivenTimer = 0;
function drive(move) {
  driven = true;
  clearTimeout(drivenTimer);
  drivenTimer = setTimeout(() => { driven = false; }, 1600);
  move();
}
function frame(list, { animate = true, maxZoom = 11 } = {}) {
  if (!list.length) return;
  const bounds = L.latLngBounds(list.map((a) => [a.lat, a.lng]));
  const options = { ...padding(), maxZoom };
  drive(() => (animate && !reduceMotion
    ? props.map.flyToBounds(bounds, { ...options, duration: 0.7 })
    : props.map.fitBounds(bounds, { ...options, animate: false })));
}
function goHome(options) {
  scope.value = null;
  selectedId.value = null;
  frame(homeItems.value, options?.animate === false ? { animate: false } : {});
  atHome.value = true;
  toStart();
}
function goFar() {
  const far = [...elsewhere.value];
  frame(far);
  atHome.value = false;
  setScope(t('Ailleurs'), far);
}
function setScope(name, list) {
  scope.value = { title: `${name} · ${list.length}`, ids: new Set(list.map((a) => a.id)) };
  selectedId.value = props.docked ? null : (items.value.find((a) => scope.value.ids.has(a.id))?.id ?? null);
  toStart();
}

// Bande remise au début. Le navigateur garde sinon calée la fiche affichée
// avant que la liste change (« scroll snap »).
function toStart() {
  stripLocked = Date.now() + 700;
  nextTick(() => strip.value?.scrollTo({ left: 0, behavior: 'instant' }));
}

function openGroup(group) {
  const list = items.value.filter((a) => group.ids.has(a.id));
  if (!list.length) return;
  atHome.value = false;
  if (list.length === 1) { select(list[0].id); return; }
  const bounds = L.latLngBounds(list.map((a) => [a.lat, a.lng]));
  const samePlace = bounds.getNorthEast().distanceTo(bounds.getSouthWest()) < 60;
  if (!samePlace && props.map.getZoom() < MAX_ZOOM) {
    scope.value = null;
    const pad = padding();
    const fit = props.map.getBoundsZoom(bounds, false, L.point(pad.paddingTopLeft).add(pad.paddingBottomRight));
    // Toujours se rapprocher franchement : un toucher doit séparer les albums.
    const zoom = Math.min(MAX_ZOOM, Math.max(fit, props.map.getZoom() + 1.5));
    flyTo(bounds.getCenter(), zoom);
    selectedId.value = props.docked ? null : list[0].id;
  } else {
    setScope(groupTitle(list), list);
    if (samePlace && props.map.getZoom() < 9) flyTo(bounds.getCenter(), 11);
  }
}
/** Centre un point dans la partie visible (au-dessus de la bande, sous le sélecteur). */
function flyTo(latlng, zoom) {
  const pad = padding();
  const offset = L.point((pad.paddingBottomRight[0] - pad.paddingTopLeft[0]) / 2, (pad.paddingBottomRight[1] - pad.paddingTopLeft[1]) / 2);
  const target = props.map.unproject(props.map.project(latlng, zoom).add(offset), zoom);
  drive(() => props.map.flyTo(target, zoom, reduceMotion ? { animate: false } : { duration: 0.7 }));
}

// ------------------------------------------------------------------ repères

let layer = null;
const elementOf = new Map(); // clé du groupe → élément du repère

function draw() {
  if (!layer) return;
  const zoom = props.map.getZoom();
  const project = (lat, lng) => props.map.project([lat, lng], zoom);
  const found = clusterItems(items.value, project);
  groups.value = found.map((g) => ({ key: g.key, lat: g.lat, lng: g.lng, ids: new Set(g.items.map((a) => a.id)) }));

  const entries = found.map((g) => {
    const size = g.items.length > 1 ? clusterSize(g.items.length) : SINGLE_SIZE;
    const text = g.items.length > 1 ? placeOf(g.items).name : g.items[0].title;
    const width = Math.min(150, (text || '').length * 7 + 16);
    const half = size / 2;
    return {
      key: g.key, size, text, group: g,
      body: [g.pt.x - half, g.pt.y - half, g.pt.x + half, g.pt.y + half],
      label: text ? [g.pt.x - width / 2, g.pt.y + half + 2, g.pt.x + width / 2, g.pt.y + half + 24] : null,
    };
  });
  const labelled = visibleLabels(entries);

  layer.clearLayers();
  elementOf.clear();
  for (const e of entries) {
    const { group } = e;
    const n = group.items.length;
    const album = group.items[0];
    // ⚠️ Leaflet insère ce HTML tel quel : toute donnée passe par escapeHtml.
    const body = n > 1
      ? `<span class="ml-spot-n">${n}</span>`
      : (album.thumb ? `<img src="${escapeHtml(album.thumb)}" alt="" onerror="this.remove()">` : '');
    const marker = L.marker([group.lat, group.lng], {
      icon: L.divIcon({
        className: `ml-spot ${n > 1 ? 'is-group' : 'is-one'}${labelled.has(e.key) ? ' has-label' : ''}`,
        html: `<span class="ml-spot-body">${body}</span>${e.text ? `<span class="ml-spot-label">${escapeHtml(e.text)}</span>` : ''}`,
        iconSize: [e.size, e.size],
        iconAnchor: [e.size / 2, e.size / 2],
      }),
      riseOnHover: true,
      zIndexOffset: n * 10,
    });
    const ref = groups.value.find((g) => g.key === group.key);
    marker.on('click', () => openGroup(ref));
    // Clavier : Leaflet rend le repère accessible, mais n'y réagit pas seul.
    marker.on('keydown', (event) => {
      if (!['Enter', ' '].includes(event.originalEvent.key)) return;
      event.originalEvent.preventDefault();
      openGroup(ref);
    });
    marker.addTo(layer);
    const el = marker.getElement();
    if (el) {
      el.setAttribute('aria-label', n > 1
        ? `${e.text || t('Autres lieux')}, ${tc(':count album|:count albums', n)}`
        : album.title);
      elementOf.set(group.key, el);
    }
  }
  light();
}

// Le lieu de l'album choisi (ou survolé dans la liste) s'allume.
function light() {
  const id = hoveredId.value ?? selectedId.value;
  for (const g of groups.value) elementOf.get(g.key)?.classList.toggle('is-on', id !== null && g.ids.has(id));
}
watch([selectedId, hoveredId], light);

function refreshVisible() {
  const size = props.map.getSize();
  const bottom = size.y - panelHeight();
  const next = new Set();
  for (const a of items.value) {
    const pt = props.map.latLngToContainerPoint([a.lat, a.lng]);
    if (pt.x >= 0 && pt.y >= 0 && pt.x <= size.x && pt.y <= bottom) next.add(a.id);
  }
  visibleIds.value = next;
}
function onMoveEnd() {
  if (!driven) { scope.value = null; atHome.value = false; }
  refreshVisible();
  // La fiche choisie n'est plus dans la liste : la première prend la suite.
  if (!listed.value.some((a) => a.id === selectedId.value)) selectedId.value = props.docked ? null : (listed.value[0]?.id ?? null);
  else if (!props.docked) nextTick(() => scrollToCard(selectedId.value, 'auto'));
}

// ---------------------------------------------------------- liste ↔ carte

function scrollToCard(id, behavior = 'smooth') {
  const root = props.docked ? document.getElementById('map-panel') : strip.value;
  const el = root?.querySelector(`[data-album="${CSS.escape(String(id))}"]`);
  if (!el) return;
  stripLocked = Date.now() + 700;
  if (props.docked) el.scrollIntoView({ block: 'nearest', behavior: reduceMotion ? 'auto' : behavior });
  else strip.value.scrollTo({ left: el.offsetLeft - strip.value.offsetLeft - 16, behavior: reduceMotion ? 'auto' : behavior });
}
function onStripScroll() {
  if (Date.now() < stripLocked || !strip.value) return;
  const from = strip.value.scrollLeft + 16;
  let best = null;
  for (const el of strip.value.querySelectorAll('[data-album]')) {
    const d = Math.abs(el.offsetLeft - strip.value.offsetLeft - from);
    if (!best || d < best.d) best = { d, id: el.dataset.album };
  }
  if (best) selectedId.value = best.id;
}
function select(id) {
  selectedId.value = id;
  nextTick(() => scrollToCard(id));
}

// ---------------------------------------------------------------- recherche

function focusAlbum(id) {
  const a = items.value.find((x) => String(x.id) === String(id));
  if (!a) return;
  scope.value = null;
  atHome.value = false;
  selectedId.value = a.id;
  flyTo([a.lat, a.lng], Math.max(props.map.getZoom(), 12));
}
function focusPlace(lat, lng) {
  scope.value = null;
  atHome.value = false;
  selectedId.value = null;
  flyTo([lat, lng], 11);
}
defineExpose({ focusAlbum, focusPlace });

// -------------------------------------------------------------------- vie

// Le crédit OpenStreetMap reste visible au-dessus de la bande.
let observer = null;
function reserve() {
  props.map.getContainer().style.setProperty('--ml-map-bottom', props.docked ? '0px' : `${panelHeight()}px`);
}
watch(() => props.docked, () => nextTick(() => {
  observer?.disconnect();
  if (panel.value) observer?.observe(panel.value);
  reserve();
  goHome({ animate: false });
}));

let framed = false;
watch(items, async () => {
  await nextTick();
  reserve();
  if (!framed && items.value.length) {
    framed = true;
    goHome({ animate: false });
  }
  draw();
  refreshVisible();
  if (!props.docked && !listed.value.some((a) => a.id === selectedId.value)) { selectedId.value = listed.value[0]?.id ?? null; toStart(); }
});

onMounted(async () => {
  layer = L.layerGroup().addTo(props.map);
  props.map.on('zoomend', draw);
  props.map.on('moveend', onMoveEnd);
  if (window.ResizeObserver) {
    observer = new ResizeObserver(reserve);
    if (panel.value) observer.observe(panel.value);
  }
  await nextTick();
  if (!layer) return;
  reserve();
  if (items.value.length) {
    framed = true;
    goHome({ animate: false });
    draw();
    refreshVisible();
    if (!props.docked) { selectedId.value = listed.value[0]?.id ?? null; toStart(); }
  }
});

onBeforeUnmount(() => {
  clearTimeout(drivenTimer);
  observer?.disconnect();
  props.map.off('zoomend', draw);
  props.map.off('moveend', onMoveEnd);
  props.map.stop?.();
  layer?.remove();
  layer = null;
  props.map.getContainer().style.removeProperty('--ml-map-bottom');
});
</script>

<style>
/* Repères de la carte des albums (injectés par Leaflet : styles globaux). */
.ml-spot { background: none; border: 0; }
.ml-spot-body {
  display: grid; place-items: center; width: 100%; height: 100%; overflow: hidden;
  border: 3px solid var(--color-snow); box-shadow: 0 3px 10px rgb(28 25 23 / .32);
  transition: transform .15s ease, box-shadow .15s ease;
}
.ml-spot.is-group .ml-spot-body { border-radius: 50%; background: #92400e; color: var(--color-snow); }
.ml-spot.is-one .ml-spot-body { border-radius: 12px; background: #d6d3d1; }
.ml-spot.is-one img { width: 100%; height: 100%; object-fit: cover; }
[data-mode='friends'] .ml-spot.is-group .ml-spot-body { background: #115e59; }
.ml-spot-n { font: 700 16px/1 var(--font-sans); }
.ml-spot-label {
  position: absolute; left: 50%; top: calc(100% + 2px); transform: translateX(-50%);
  max-width: 150px; padding: 0 8px; border-radius: 11px;
  background: rgb(255 255 255 / .93); color: var(--color-ink);
  font: 700 12px/21px var(--font-sans); white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
  visibility: hidden; pointer-events: none;
}
.ml-spot.has-label .ml-spot-label, .ml-spot.is-on .ml-spot-label { visibility: visible; }
.ml-spot.is-on { z-index: 9999 !important; }
.ml-spot.is-on .ml-spot-body { box-shadow: 0 0 0 4px #f59e0b, 0 4px 14px rgb(28 25 23 / .45); transform: scale(1.06); }
.ml-spot.is-on .ml-spot-label { background: var(--color-ink); color: var(--color-snow); top: calc(100% + 6px); }
.ml-spot:focus-visible { outline: none; }
.ml-spot:focus-visible .ml-spot-body { box-shadow: 0 0 0 4px #2563eb; }
@media (prefers-reduced-motion: reduce) { .ml-spot-body { transition: none; } }

.ml-map-pill {
  flex-shrink: 0; height: 36px; padding: 0 13px; border-radius: 18px;
  border: 1px solid var(--color-surface-300); background: var(--color-white);
  font-size: 13px; font-weight: 700; color: var(--color-brand-800); white-space: nowrap;
}
.ml-map-pill:hover { background: var(--color-surface-50); }
[data-theme='dark'] .ml-map-pill { color: var(--color-brand-300); }
</style>
