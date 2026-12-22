<template>
  <!-- Par-dessus la carte : seuls les contrôles captent le pointeur. -->
  <div class="pointer-events-none absolute inset-0 z-[1000]">
    <!-- Ordinateur : les arbres d'un lieu posés sur la ville ; les parents et
         enfants nés ailleurs y sont des pastilles (un clic suit le fil). -->
    <Transition name="ml-place">
      <div
        v-if="placeOnMap && card2"
        ref="overlay"
        class="ml-place-card pointer-events-auto absolute rounded-3xl border border-white/60 bg-white/[.96] p-4 backdrop-blur-md dark:border-surface-200 dark:bg-surface-50/[.96]"
        :style="{ left: `${anchor.x}px`, top: `${anchor.y}px`, transform: 'translate(-50%, -50%)', maxWidth: `${room.w}px` }"
      >
        <OriginsPlaceGrid
          class="relative"
          :grid="card2.grid" :place="card2.place" :picked="picked" :picked-id="pickedId" :me-id="meId"
          :color-of="colorOf" :years="years" :short-first="shortFirst" scroll-class=""
          :scale="gridScale" :max-height="`${room.h - 120}px`" large
          @pick="pickedId = $event" @branch="branch = $event; placeView = null" @back="placeView = null" @follow="followTo(byId.get($event))"
        />
      </div>
    </Transition>
    <!-- Grille posée sur la ville : le panneau s'efface le temps de la lire. -->
    <!-- Ordinateur (docked) : le même panneau, dans la colonne de la page. -->
    <Teleport to="#map-panel" :disabled="!docked">
    <Transition name="ml-card">
    <div v-show="docked || (!placeOnMap && !travelling)" :class="docked ? '' : 'absolute inset-x-0 bottom-12 sm:bottom-6 flex justify-center px-3'">
      <div
        ref="card"
        class="pointer-events-auto w-full"
        :class="docked ? '' : ['rounded-2xl border border-surface-200 bg-white/95 p-3 shadow-warm-lg backdrop-blur dark:bg-surface-50/95', placeView ? 'max-w-6xl' : 'max-w-xl']"
        @keydown.esc="emit('close')"
      >
        <div class="flex items-center gap-2">
          <component :is="docked ? 'h1' : 'p'" class="min-w-0 flex-1 truncate text-surface-900" :class="docked ? 'text-display text-[22px] leading-7' : 'font-semibold'">
            {{ $t('Mes origines') }}<span v-if="growingYear" class="ml-2 font-display text-brand-700 dark:text-brand-300 tabular-nums">{{ growingYear }}</span>
          </component>
          <!-- Téléphone et tablette : « Remonter le fil » est l'état normal ;
               la croix y ramène depuis « Tout voir » ou les arbres d'un lieu. -->
          <button
            v-if="state === 'ready' && !docked && !walk && !arrival && me"
            type="button"
            class="-my-1 -mr-1 h-10 w-10 shrink-0 rounded-full flex items-center justify-center text-surface-500 hover:bg-surface-100 hover:text-surface-800"
            :aria-label="$t('Fermer et revenir à « Remonter le fil »')"
            @click="startWalk"
          >
            <svg class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2.4" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" d="M6 18L18 6M6 6l12 12" /></svg>
          </button>
        </div>

        <p v-if="state === 'loading'" class="mt-1 text-sm text-surface-600">{{ $t('On remonte l’arbre…') }}</p>

        <template v-else-if="state === 'empty'">
          <p class="mt-1 text-sm text-surface-600">
            {{ $t('Pas encore de lieu de naissance connu pour toi ou tes ancêtres : complète les lieux de naissance dans l’arbre.') }}
          </p>
          <p v-if="pending" class="mt-1 text-xs text-surface-500">{{ pendingLabel }}</p>
        </template>

        <!-- Fil suivi jusqu'à un autre lieu : on est arrivé, la carte reste
             visible ; ses arbres ne s'ouvrent que si on le demande. -->
        <template v-else-if="state === 'ready' && arrival">
          <p class="mt-1 text-sm text-surface-700">
            <a :href="`/people/${arrival.person.id}`" class="font-semibold text-surface-900 hover:underline">{{ arrival.person.name }}</a><span v-if="years(arrival.person)" class="text-surface-500"> ({{ years(arrival.person) }})</span>
            <span class="block text-xs text-surface-600">{{ $t(arrival.person.gender === 'F' ? 'Née à :place' : (arrival.person.gender === 'M' ? 'Né à :place' : 'Né·e à :place'), { place: arrival.place }) }}</span>
          </p>
          <div class="mt-3 flex gap-2">
            <button v-if="arrival.count > 1" type="button" class="flex-1 h-11 rounded-xl bg-brand-700 px-3 text-sm font-semibold text-snow" @click="openArrival">{{ $t('Ouvrir l’arbre (:count)', { count: arrival.count }) }}</button>
            <button type="button" class="flex-1 h-11 rounded-xl border border-surface-300 px-3 text-sm font-semibold text-surface-700" @click="startWalk">{{ $t('Remonter le fil') }}</button>
          </div>
        </template>

        <!-- Lieu très peuplé : ses ancêtres en grille, une colonne par nom de
             famille, une rangée par génération (la plus ancienne en haut). -->
        <template v-else-if="state === 'ready' && placeView && placeGrid && !placeOnMap">
          <OriginsPlaceGrid
            :grid="placeGrid" :place="placeView.place" :picked="picked" :picked-id="pickedId" :me-id="meId"
            :color-of="colorOf" :years="years" :short-first="shortFirst"
            @pick="pickedId = $event" @branch="branch = $event; placeView = null" @back="placeView = null"
            @follow="followTo(byId.get($event))"
          />
        </template>

        <!-- « Remonter le fil » : de moi, de parent en parent, au choix -->
        <template v-else-if="state === 'ready' && walk">
          <div class="mt-1 flex items-center gap-2">
            <p class="min-w-0 flex-1 text-sm font-semibold text-surface-800">🧭 {{ $t('Remonter le fil') }}</p>
            <button v-if="walk.length > 1" type="button" class="shrink-0 text-xs font-semibold text-brand-700 dark:text-brand-300 hover:underline" @click="walk = walk.slice(0, -1)">{{ $t('Revenir') }}</button>
            <button v-if="docked" type="button" class="shrink-0 text-xs font-semibold text-surface-500 hover:underline" @click="walk = null">{{ $t('Quitter') }}</button>
          </div>
          <!-- Fil d'Ariane : revenir à n'importe quelle étape -->
          <div class="mt-2 flex items-center gap-1 text-xs" :class="docked ? 'flex-wrap' : 'overflow-x-auto [scrollbar-width:none] [&>*]:shrink-0'">
            <template v-for="(id, i) in walk" :key="id">
              <span v-if="i" class="text-surface-400" aria-hidden="true">→</span>
              <button
                type="button"
                class="rounded-full border px-2 py-0.5"
                :class="i === walk.length - 1 ? 'border-brand-500 bg-brand-50 text-brand-800 dark:bg-brand-500/15 dark:text-brand-200 font-semibold' : 'border-surface-200 text-surface-700 hover:bg-surface-100'"
                @click="walk = walk.slice(0, i + 1)"
              >{{ i === 0 ? $t('Toi') : (byId.get(id)?.first_name || byId.get(id)?.name) }}</button>
            </template>
          </div>
          <!-- La personne du moment -->
          <div v-if="walkHere" class="mt-3 flex items-center gap-3">
            <span class="h-4 w-4 shrink-0 rounded-full" :style="{ backgroundColor: colorOf(walkHere) }" aria-hidden="true"></span>
            <div class="min-w-0">
              <a :href="`/people/${walkHere.id}`" class="font-semibold text-surface-900 hover:underline">{{ walkHere.name }}</a>
              <span v-if="years(walkHere)" class="text-sm text-surface-500"> ({{ years(walkHere) }})</span>
              <p class="text-xs text-surface-600">{{ walkHere.birth_place ? $t(walkHere.gender === 'F' ? 'Née à :place' : (walkHere.gender === 'M' ? 'Né à :place' : 'Né·e à :place'), { place: shortPlace(walkHere.birth_place) }) : $t('Lieu de naissance inconnu') }}</p>
            </div>
          </div>
          <!-- Ses deux parents : on choisit le fil à suivre -->
          <div class="mt-3 grid grid-cols-2 gap-2">
            <button
              v-for="opt in walkParents"
              :key="opt.key"
              type="button"
              :disabled="!opt.person"
              class="rounded-xl border px-3 py-2.5 text-left transition-colors disabled:cursor-not-allowed disabled:opacity-45"
              :class="opt.person ? 'border-surface-300 hover:border-brand-400 hover:bg-brand-50 dark:hover:bg-brand-500/10' : 'border-dashed border-surface-300'"
              @click="opt.person && (walk = [...walk, opt.person.id])"
            >
              <span class="block text-[11px] font-semibold uppercase tracking-wide text-surface-500">{{ opt.label }}</span>
              <template v-if="opt.person">
                <span class="mt-0.5 flex items-center gap-1.5 font-semibold text-surface-900">
                  <span class="h-2.5 w-2.5 shrink-0 rounded-full" :style="{ backgroundColor: colorOf(opt.person) }" aria-hidden="true"></span>
                  <span class="truncate">{{ opt.person.first_name || opt.person.name }}<span v-if="opt.person.birth_year" class="font-normal text-surface-500"> · {{ opt.person.birth_year }}</span></span>
                </span>
                <span class="block truncate text-xs text-surface-600">{{ opt.person.birth_place ? shortPlace(opt.person.birth_place) : $t('Lieu inconnu') }}</span>
              </template>
              <span v-else class="mt-0.5 block text-sm text-surface-500">{{ $t('Inconnu·e') }}</span>
            </button>
          </div>
          <p v-if="walkHere && !walkParents.some((o) => o.person)" class="mt-2 text-xs text-surface-500">{{ $t('Le fil s’arrête ici : pas d’ancêtre connu au-delà.') }}</p>
          <!-- Retour à l'affichage complet (tous les ancêtres, réglages) -->
          <button v-if="!docked" type="button" class="mt-3 w-full h-10 rounded-xl border border-surface-300 text-sm font-semibold text-surface-700 hover:bg-surface-100" @click="seeAll">{{ $t('Tout voir') }}</button>
        </template>

        <template v-else-if="state === 'ready'">
          <!-- Remonter le fil, de parent en parent (plus lisible sur téléphone) -->
          <button
            v-if="me && docked"
            type="button"
            class="mt-2 flex w-full items-center justify-center gap-2 rounded-xl border border-brand-300 bg-brand-50 px-3 py-2 text-sm font-semibold text-brand-800 hover:bg-brand-100 dark:border-brand-500/40 dark:bg-brand-500/10 dark:text-brand-200"
            @click="startWalk"
          >🧭 {{ $t('Remonter le fil, de parent en parent') }}</button>
          <!-- Côté : tout, ou seulement les ancêtres de mon père / de ma mère -->
          <div class="mt-2 rounded-full border border-surface-200 p-0.5 text-sm" :class="docked ? 'inline-flex' : 'grid grid-cols-3'" role="radiogroup" :aria-label="$t('Côté')">
            <button
              v-for="opt in sideOptions"
              :key="opt.value ?? 'all'"
              type="button"
              role="radio"
              :aria-checked="side === opt.value"
              :disabled="opt.disabled"
              :class="[side === opt.value ? 'bg-brand-600 text-white' : 'text-surface-700 hover:bg-surface-100', docked ? 'py-1 px-3' : 'h-10 px-1 text-[13px] font-semibold whitespace-nowrap']"
              class="rounded-full transition-colors disabled:opacity-40"
              @click="side = opt.value"
            >{{ opt.label }}</button>
          </div>

          <!-- Téléphone : une branche touchée sur la carte, et de quoi en sortir -->
          <button v-if="!docked && branch" type="button" class="mt-2 inline-flex h-9 max-w-full items-center gap-2 rounded-full border border-brand-500 bg-brand-50 px-3 text-sm font-semibold text-brand-800 dark:bg-brand-500/15 dark:text-brand-200" @click="branch = null">
            <span class="truncate">{{ $t('Branche de :name', { name: byId.get(branch)?.name || '' }) }}</span><span aria-hidden="true">✕</span>
          </button>

          <template v-if="docked">
          <!-- Toute l'ascendance, ou une seule branche jusqu'à un ancêtre -->
          <label class="mt-2 block text-xs font-medium text-surface-600" for="origins-branch">{{ $t('Afficher') }}</label>
          <select id="origins-branch" v-model="branch" class="form-input mt-1 text-sm">
            <option :value="null">{{ $t('Tous mes ancêtres (:count lieux de naissance)', { count: placedCount }) }}</option>
            <option v-if="branch && !tops.some((t) => t.id === branch)" :value="branch">{{ $t('Branche de :name', { name: byId.get(branch)?.name || '' }) }}</option>
            <optgroup :label="$t('Une branche, de moi jusqu’à…')">
              <option v-for="top in tops" :key="top.id" :value="top.id">{{ topLabel(top) }}</option>
            </optgroup>
          </select>

          <!-- Branche choisie : la chaîne de moi jusqu'à l'ancêtre ; un nom = centrer la carte sur lui -->
          <div v-if="branch && chain.length > 1" class="mt-2 flex flex-wrap items-center gap-1 text-xs">
            <template v-for="(p, i) in chain" :key="p.id">
              <span v-if="i" class="text-surface-400" aria-hidden="true">→</span>
              <button
                type="button"
                class="rounded-full border px-2 py-0.5 hover:bg-surface-100"
                :class="placed(p) ? 'border-surface-200 text-surface-800' : 'border-dashed border-surface-300 text-surface-500'"
                :title="placed(p) ? p.birth_place : $t('Lieu de naissance inconnu')"
                @click="focusOn(p)"
              >{{ p.first_name || p.name }}</button>
            </template>
          </div>
          <p v-else class="mt-1 text-xs text-surface-500">{{ $t('Touche un point ou un fil pour ne voir que cette branche et ses ancêtres.') }}</p>

          <!-- Légende : une couleur par nom de famille ; un nom = sa lignée -->
          <div class="mt-2 flex flex-wrap gap-1.5">
            <button
              v-for="s in shownLegend"
              :key="s.key"
              type="button"
              class="inline-flex items-center gap-1.5 rounded-full border px-2 py-0.5 text-xs transition-opacity"
              :class="[surnameFilter && surnameFilter !== s.key ? 'opacity-40' : '', surnameFilter === s.key ? 'border-surface-500' : 'border-surface-200']"
              :title="$t('Ne montrer que la lignée :name', { name: s.label })"
              @click="surnameFilter = surnameFilter === s.key ? null : s.key"
            >
              <span class="h-2.5 w-2.5 rounded-full" :style="{ backgroundColor: s.color }" aria-hidden="true"></span>
              {{ s.label }} <span class="text-surface-500">{{ s.count }}</span>
            </button>
            <button v-if="legend.length > LEGEND_SIZE + 2" type="button" class="px-2 py-0.5 text-xs font-semibold text-brand-700 dark:text-brand-300 hover:underline" @click="allNames = !allNames">
              {{ allNames ? $t('Réduire') : $tc('Voir l’autre nom|Voir les :count autres noms', legend.length - LEGEND_SIZE) }}
            </button>
          </div>

          <p v-if="missingCount || pending" class="mt-2 text-xs text-surface-500">
            <template v-if="missingCount">{{ tc(':count ancêtre sans lieu de naissance connu (pas sur la carte).|:count ancêtres sans lieu de naissance connu (pas sur la carte).', missingCount) }}</template>
            <template v-if="pending">{{ missingCount ? ' ' : '' }}{{ pendingLabel }}</template>
          </p>
          </template>
        </template>
      </div>
    </div>
    </Transition>
    </Teleport>
  </div>
</template>

<script setup>
import { ref, computed, watch, nextTick, onMounted, onBeforeUnmount } from 'vue';
import L from '@/utils/leafletHeat';
import axios from 'axios';
import { t, tc } from '@/i18n';
import { apiError } from '@/utils/apiError';
import { useToast } from '@/Composables/useToast';
import { useTheme } from '@/Composables/useTheme';
import OriginsPlaceGrid from '@/Components/OriginsPlaceGrid.vue';

const props = defineProps({
  map: { type: Object, required: true },
  // Panneau dans la colonne de la page (#map-panel) au lieu de flotter.
  docked: { type: Boolean, default: false },
  initialBranch: { type: String, default: null },
  initialSide: { type: String, default: null }, // 'pere' | 'mere' | null
});
const emit = defineEmits(['close', 'update:branch', 'update:side']);
const toast = useToast();
const { isDark } = useTheme();

// Téléphone : la grille d'un lieu reste dans le panneau, le cadrage ignore les extrêmes.
const narrow = window.matchMedia?.('(max-width: 639px)').matches ?? false;
const state = ref('loading');
const people = ref([]);
const meId = ref(null);
const pending = ref(0);
const branch = ref(props.initialBranch);
const surnameFilter = ref(null);
const side = ref(['pere', 'mere'].includes(props.initialSide) ? props.initialSide : null);

let layer = null;
const card = ref(null);

const byId = computed(() => new Map(people.value.map((p) => [p.id, p])));
const placed = (p) => p && p.latitude !== null && p.longitude !== null;
const placedCount = computed(() => people.value.filter((p) => placed(p) && inSide(p)).length);
const missingCount = computed(() => people.value.filter((p) => !placed(p) && inSide(p)).length);
const pendingLabel = computed(() => tc(':count lieu est en cours de localisation : il apparaîtra sur la carte dans quelques minutes.|:count lieux sont en cours de localisation : ils apparaîtront sur la carte dans quelques minutes.', pending.value));

// Nom de famille sans accents ni casse : « Eiselé » = « EISELE ».
const surnameKey = (s) => (s || '?').normalize('NFD').replace(/[̀-ͯ]/g, '').toUpperCase().trim();
const PALETTE = [
  '#2563eb', '#dc2626', '#16a34a', '#d97706', '#7c3aed', '#0891b2', '#db2777', '#65a30d',
  '#ea580c', '#4f46e5', '#0d9488', '#a16207', '#9333ea', '#be123c', '#166534', '#1e40af',
  '#c026d3', '#0e7490', '#b91c1c', '#4d7c0f', '#6d28d9', '#c2410c', '#0369a1', '#831843',
  '#15803d', '#92400e', '#475569', '#e11d48', '#059669', '#7e22ce', '#ca8a04', '#1d4ed8',
];
// Couleurs attribuées par ordre de proximité (le nom le plus proche de moi en premier).
const colors = computed(() => {
  const map = new Map();
  [...people.value].sort((a, b) => a.generation - b.generation).forEach((p) => {
    const k = surnameKey(p.surname);
    if (!map.has(k)) map.set(k, PALETTE[map.size % PALETTE.length]);
  });
  return map;
});
const colorOf = (p) => colors.value.get(surnameKey(p?.surname)) || '#64748b';

const legend = computed(() => {
  const counts = new Map();
  // Avec une branche choisie : seulement les noms de cette branche.
  const pool = branch.value ? people.value.filter((p) => shown.value.has(p.id)) : people.value.filter(inSide);
  for (const p of pool) {
    const k = surnameKey(p.surname);
    const e = counts.get(k) || { key: k, label: p.surname || t('Nom inconnu'), count: 0, gen: p.generation };
    e.count++;
    e.gen = Math.min(e.gen, p.generation);
    counts.set(k, e);
  }
  return [...counts.values()].sort((a, b) => a.gen - b.gen || b.count - a.count).map((e) => ({ ...e, color: colors.value.get(e.key) }));
});

// Colonne (ordinateur) : les noms les plus proches de moi d'abord, le reste à
// la demande ; le nom choisi reste toujours visible.
const LEGEND_SIZE = 12;
const allNames = ref(false);
const shownLegend = computed(() => {
  if (!props.docked || allNames.value || legend.value.length <= LEGEND_SIZE + 2) return legend.value;
  return legend.value.filter((s, i) => i < LEGEND_SIZE || s.key === surnameFilter.value);
});

// Ancêtres d'une fiche (elle comprise).
function ancestorsOf(id, acc = new Set()) {
  const p = byId.value.get(id);
  if (!p || acc.has(id)) return acc;
  acc.add(id);
  for (const parent of [p.father_id, p.mother_id]) if (parent) ancestorsOf(parent, acc);
  return acc;
}
const me = computed(() => byId.value.get(meId.value));
// Côté choisi : moi et les ancêtres de mon père ou de ma mère ; sinon tout.
const sideSet = computed(() => {
  const parentId = side.value === 'pere' ? me.value?.father_id : side.value === 'mere' ? me.value?.mother_id : null;
  if (!side.value || !parentId) return null;
  return ancestorsOf(parentId, new Set([meId.value]));
});
const inSide = (p) => !sideSet.value || sideSet.value.has(p.id);
const sideOptions = computed(() => [
  { value: null, label: t('Tout') },
  { value: 'pere', label: t('Côté paternel'), disabled: !me.value?.father_id },
  { value: 'mere', label: t('Côté maternel'), disabled: !me.value?.mother_id },
]);

// Ancêtres les plus hauts : sans parent connu dans la liste.
const tops = computed(() => people.value
  .filter((p) => p.id !== meId.value && !p.father_id && !p.mother_id && inSide(p))
  .sort((a, b) => b.generation - a.generation || (a.birth_year ?? 9999) - (b.birth_year ?? 9999)));
const years = (p) => [p.birth_year, p.death_year].filter(Boolean).join('-');
const topLabel = (p) => `${p.name}${years(p) ? ` (${years(p)})` : ''} · ${tc(':count génération|:count générations', p.generation)}`;

// Chemin de moi jusqu'à un ancêtre (enfant → parent), par les liens parentaux.
function pathTo(topId) {
  const childOf = new Map();
  for (const p of people.value) {
    for (const parent of [p.father_id, p.mother_id]) if (parent && !childOf.has(parent)) childOf.set(parent, p.id);
  }
  const path = [];
  let cur = topId;
  while (cur) {
    path.push(cur);
    if (cur === meId.value) break;
    cur = childOf.get(cur);
  }
  return path.reverse();
}

const chain = computed(() => (branch.value ? pathTo(branch.value).map((id) => byId.value.get(id)).filter(Boolean) : []));

// Position affichée : chaque personne a son point. Celles nées au même
// endroit (une grande ville, ou un lieu connu seulement à la région ou au
// pays) sont rangées en mini-arbre autour du lieu : une rangée par
// génération (la plus ancienne en haut), les parents au-dessus de leurs
// enfants nés au même endroit. Écarts en pixels, recalculés au zoom.
let offsets = new Map();
let clustered = new Set();
const markerOf = new Map(); // personne seule sur son point → son marqueur
let treeEdges = new Map(); // personne d'un mini-arbre → bords gauche/droit de l'arbre (px)
// Dès 2 naissances au même lieu : un badge, à tout zoom (le clic ouvre sa
// grille ; plus de mini-arbre dessiné sur la carte, illisible).
const CLUSTER_MIN = 2;
const SPREAD_ZOOM = 11;  // zoom « ville » : écarts plus larges (un lieu = un badge, cf. CLUSTER_MIN)
// Écarts du mini-arbre (px), de plus en plus larges en zoomant.
const ROW_BASE = 26;     // entre deux générations
const COL_BASE = 24;     // entre deux personnes d'une génération
let ROW = ROW_BASE;
let COL = COL_BASE;
const LABEL_ZOOM = 12;   // zoom « quartier » : noms de famille affichés (écrans tactiles)
const touch = typeof window !== 'undefined' && window.matchMedia?.('(hover: none)').matches;
const SEPARATE_ZOOM = 9;  // à partir du zoom régional, les lieux voisins s'écartent
function computeOffsets(list) {
  offsets = new Map();
  clustered = new Set();
  treeEdges = new Map();
  const groups = new Map();
  for (const p of list.filter(placed)) {
    const k = `${p.latitude},${p.longitude}`;
    if (!groups.has(k)) groups.set(k, []);
    groups.get(k).push(p);
  }
  const zoom = props.map.getZoom();
  const spread = Math.min(3, Math.max(1, 1 + (zoom - SPREAD_ZOOM) * 0.6)) * (touch && zoom >= LABEL_ZOOM ? 1.4 : 1);
  ROW = ROW_BASE * spread;
  COL = COL_BASE * spread;
  // Un bloc par lieu : son mini-arbre, son badge ou son point, avec sa
  // place (positions relatives au lieu, en pixels) et son encombrement.
  const blocks = [];
  for (const g of groups.values()) {
    const center = props.map.latLngToContainerPoint([g[0].latitude, g[0].longitude]);
    if (g.length >= CLUSTER_MIN) {
      // Lieu très peuplé, vu de loin : un seul badge (pas d'arbre ni de
      // fils internes) ; il s'ouvre en zoomant au niveau de la ville.
      g.forEach((p) => clustered.add(p.id));
      const w = 34 + shortPlace(g[0].birth_place).length * 7;
      blocks.push({ center, people: g, rel: new Map(g.map((p) => [p.id, L.point(0, 0)])), box: [-14, -14, w - 14, 14] });
      continue;
    }
    const rel = g.length > 1 ? layoutTree(g) : new Map([[g[0].id, L.point(0, 0)]]);
    const xs = [...rel.values()].map((v) => v.x);
    const ys = [...rel.values()].map((v) => v.y);
    const R = 9; // rayon d'un point + marge
    // Prénoms affichés à droite des points : le bloc prend leur place.
    const labels = touch && zoom >= LABEL_ZOOM ? 64 : 0;
    blocks.push({ center, people: g, rel, box: [Math.min(...xs) - R, Math.min(...ys) - R, Math.max(...xs) + R + labels, Math.max(...ys) + R] });
  }
  // Lieux voisins sans lien (Cocheren, Farébersviller, Forbach…) : leurs
  // blocs qui se chevauchent sont écartés juste ce qu'il faut.
  if (zoom >= SEPARATE_ZOOM && blocks.length > 1) separate(blocks);
  for (const b of blocks) {
    const moved0 = b.shift || L.point(0, 0);
    if (b.people.length > 1 && !clustered.has(b.people[0].id)) {
      const edges = { left: b.center.x + moved0.x + b.box[0], right: b.center.x + moved0.x + b.box[2], row: ROW, lanes: {}, exits: {}, starts: {} };
      b.people.forEach((p) => treeEdges.set(p.id, edges));
    }
    for (const p of b.people) {
      const r = b.rel.get(p.id);
      const moved = b.shift || L.point(0, 0);
      if (r.x === 0 && r.y === 0 && moved.x === 0 && moved.y === 0) continue;
      offsets.set(p.id, props.map.containerPointToLatLng(L.point(b.center.x + moved.x + r.x, b.center.y + moved.y + r.y)));
    }
  }
}

// Écarte les blocs qui se chevauchent (rectangles en pixels), en
// partageant le déplacement entre les deux, par petites passes.
function separate(blocks) {
  const GAP = 6;
  blocks.forEach((b) => { b.shift = L.point(0, 0); });
  const rect = (b) => [b.center.x + b.shift.x + b.box[0], b.center.y + b.shift.y + b.box[1], b.center.x + b.shift.x + b.box[2], b.center.y + b.shift.y + b.box[3]];
  for (let pass = 0; pass < 40; pass++) {
    let moved = false;
    for (let i = 0; i < blocks.length; i++) {
      for (let j = i + 1; j < blocks.length; j++) {
        const a = rect(blocks[i]);
        const c = rect(blocks[j]);
        const ox = Math.min(a[2], c[2]) - Math.max(a[0], c[0]) + GAP;
        const oy = Math.min(a[3], c[3]) - Math.max(a[1], c[1]) + GAP;
        if (ox <= 0 || oy <= 0) continue;
        moved = true;
        // Sur l'axe où le chevauchement est le plus petit, chacun recule de moitié.
        if (ox < oy) {
          const dir = (a[0] + a[2]) <= (c[0] + c[2]) ? -1 : 1;
          blocks[i].shift = blocks[i].shift.add([dir * ox / 2, 0]);
          blocks[j].shift = blocks[j].shift.add([-dir * ox / 2, 0]);
        } else {
          const dir = (a[1] + a[3]) <= (c[1] + c[3]) ? -1 : 1;
          blocks[i].shift = blocks[i].shift.add([0, dir * oy / 2]);
          blocks[j].shift = blocks[j].shift.add([0, -dir * oy / 2]);
        }
      }
    }
    if (!moved) break;
  }
}

// Mini-arbre d'un lieu : rangées par génération, de la plus jeune (en bas)
// à la plus ancienne (en haut) ; dans une rangée, chacun au-dessus de ses
// enfants du même lieu, sinon par ordre de naissance. Positions relatives au lieu.
function layoutTree(g) {
  const gens = [...new Set(g.map((p) => p.generation))].sort((a, b) => a - b);
  const x = new Map();
  const rel = new Map();
  gens.forEach((gen, r) => {
    const row = g.filter((p) => p.generation === gen);
    const key = (p) => {
      const kids = g.filter((c) => (c.father_id === p.id || c.mother_id === p.id) && x.has(c.id));
      const kx = kids.length ? kids.reduce((s, c) => s + x.get(c.id), 0) / kids.length : Infinity;
      // Le père à gauche, la mère à droite, autour de leur enfant.
      const side = kids.some((c) => c.mother_id === p.id) ? 0.1 : 0;
      return [kx + side, p.birth_year ?? 9999];
    };
    row.sort((a, b) => { const ka = key(a); const kb = key(b); return ka[0] - kb[0] || ka[1] - kb[1]; });
    row.forEach((p, i) => x.set(p.id, (i - (row.length - 1) / 2) * COL));
    const y = ((gens.length - 1) / 2 - r) * ROW;
    row.forEach((p) => rel.set(p.id, L.point(x.get(p.id), y)));
  });
  return rel;
}
const pos = (p) => offsets.get(p.id) || L.latLng(p.latitude, p.longitude);

// ---- « Remonter le fil » : de moi, de parent en parent -------------------
const walk = ref(null); // ids, de moi jusqu'à la personne du moment
const walkHere = computed(() => (walk.value ? byId.value.get(walk.value[walk.value.length - 1]) : null));
const walkParents = computed(() => {
  const p = walkHere.value;
  if (!p) return [];
  return [
    { key: 'f', label: t('Père'), person: p.father_id ? byId.value.get(p.father_id) || null : null },
    { key: 'm', label: t('Mère'), person: p.mother_id ? byId.value.get(p.mother_id) || null : null },
  ];
});
// Tout voir : on quitte le fil ; la carte se recadre sur toute l'ascendance.
function seeAll() {
  walk.value = null;
}
function startWalk() {
  arrival.value = null;
  branch.value = null;
  surnameFilter.value = null;
  placeView.value = null;
  walk.value = [meId.value];
}
watch(walk, (v, old) => {
  if (state.value !== 'ready') return;
  draw({ refit: false, animate: false });
  // La carte suit : le lieu de la personne du moment (sinon on reste où l'on est).
  const here = walkHere.value;
  if (here && placed(here)) flyToVisible(L.latLng(here.latitude, here.longitude), Math.max(Math.min(props.map.getZoom(), 10), 8));
  if (!v && old && !travelling.value) draw();
});

// ---- Lieu très peuplé : grille noms de famille × générations ------------
const placeView = ref(null); // { place, ids }
const pickedId = ref(null);
const picked = computed(() => (pickedId.value ? byId.value.get(pickedId.value) : null));
watch(placeView, () => { pickedId.value = null; });
// Autre côté, branche ou lignée : la grille du lieu ne correspond plus.
watch([side, branch, surnameFilter], () => { placeView.value = null; });
const GRID_COL = 92;   // entre deux personnes d'une même case (prénom à droite du point)
const GRID_GAP = 26;   // entre deux colonnes
const GRID_ROW = 66;   // entre deux générations (prénom + année)
const GRID_LEFT = 62;  // années à gauche
const GRID_TOP = 58;   // titres des arbres en tête (place pour les pastilles des parents)
const TREE_GAP = 150; // entre deux personnes d'un arbre (le prénom est à droite du point)
// Prénom usuel, court : « Jean-Baptiste Joseph » → « Jean-Baptiste ».
const shortFirst = (p) => {
  const f = (p.first_name || p.name || '').trim().split(/\s+/)[0] || '';
  return f.length > 11 ? `${f.slice(0, 10)}…` : f;
};
const placeGrid = computed(() => {
  if (!placeView.value) return null;
  const real = placeView.value.ids.map((id) => byId.value.get(id)).filter(Boolean);
  if (!real.length) return null;
  const here = new Set(real.map((p) => p.id));
  const set = shown.value;
  // Nœuds de l'arbre : les ancêtres nés ici, plus — comme de vrais nœuds,
  // représentés par la pastille de leur lieu — leurs parents nés ailleurs et
  // leurs enfants nés ailleurs (la même personne quand elle est l'un et
  // l'autre : Marie, née à Béning, fille de Jean et mère de Marguerite).
  const nodes = new Map(real.map((p) => [p.id, { p, out: false }]));
  const outside = (q) => q && !here.has(q.id) && set.has(q.id);
  for (const p of real) {
    for (const pid of [p.father_id, p.mother_id]) {
      const q = pid ? byId.value.get(pid) : null;
      if (outside(q) && !nodes.has(q.id)) nodes.set(q.id, { p: q, out: true });
    }
  }
  for (const c of people.value) {
    if (!outside(c) || nodes.has(c.id)) continue;
    if ([c.father_id, c.mother_id].some((pid) => pid && here.has(pid))) nodes.set(c.id, { p: c, out: true, down: true });
  }
  // Né ailleurs mais lieu inconnu : rien à suivre, on ne l'affiche que s'il
  // fait le pont entre deux nœuds (enfant de l'un, parent de l'autre).
  for (const [k, n] of [...nodes]) {
    if (!n.out || placed(n.p)) continue;
    const hasParent = [n.p.father_id, n.p.mother_id].some((pid) => pid && nodes.has(pid));
    const hasChild = [...nodes.values()].some((m) => m.p.father_id === k || m.p.mother_id === k);
    if (!(hasParent && hasChild)) nodes.delete(k);
  }
  // Liens directs parent → enfant entre nœuds.
  const edges = [];
  for (const { p } of nodes.values()) {
    for (const pid of [p.father_id, p.mother_id]) if (pid && nodes.has(pid)) edges.push([p.id, pid]);
  }
  // Arbres : composantes liées (familles sans lien ici = arbres distincts).
  const root = new Map([...nodes.keys()].map((k) => [k, k]));
  const find = (k) => { while (root.get(k) !== k) k = root.get(k); return k; };
  for (const [c, a] of edges) root.set(find(c), find(a));
  const comps = new Map();
  for (const k of nodes.keys()) {
    const r = find(k);
    if (!comps.has(r)) comps.set(r, []);
    comps.get(r).push(nodes.get(k).p);
  }
  const gens = [...new Set([...nodes.values()].map((n) => n.p.generation))].sort((a, b) => b - a);
  const rowY = new Map(gens.map((g, i) => [g, GRID_TOP + 14 + i * GRID_ROW]));
  // Disposition d'un arbre : du plus jeune au plus ancien, chacun au-dessus de
  // ses enfants ; deux parents : le père à gauche, la mère à droite.
  const layoutOne = (tree) => {
    const inTree = new Set(tree.map((p) => p.id));
    const up = edges.filter(([c, a]) => inTree.has(c) && inTree.has(a));
    const x = new Map();
    let right = 0;
    for (const g of [...new Set(tree.map((p) => p.generation))].sort((a, b) => a - b)) {
      const row = tree.filter((p) => p.generation === g).map((p) => {
        const kids = up.filter(([c, a]) => a === p.id && x.has(c));
        if (!kids.length) return { p, want: null };
        const want = kids.reduce((sum, [c]) => {
          const two = up.filter(([cc]) => cc === c).length > 1;
          const off = two ? (byId.value.get(c)?.father_id === p.id ? -TREE_GAP / 2 : TREE_GAP / 2) : 0;
          return sum + x.get(c) + off;
        }, 0) / kids.length;
        return { p, want };
      });
      for (const r of row) if (r.want === null) { r.want = right; right += TREE_GAP; }
      row.sort((a, b) => a.want - b.want);
      // Deux voisins qui ont chacun leurs deux parents : écart double, pour que
      // chaque couple reste groupé au-dessus de son enfant (pas de croisement).
      const couple = (p) => up.filter(([c]) => c === p.id).length > 1;
      let last = -Infinity;
      let prev = null;
      for (const r of row) {
        const gap = prev && couple(prev) && couple(r.p) ? TREE_GAP * 2 : TREE_GAP;
        const at = Math.max(r.want, last + gap);
        x.set(r.p.id, at);
        last = at;
        prev = r.p;
        right = Math.max(right, at + TREE_GAP);
      }
    }
    const min = Math.min(...x.values());
    for (const [k, v] of x) x.set(k, v - min);
    return { x, width: Math.max(...x.values()) };
  };
  // Les plus grands arbres d'abord (en ancêtres nés ici).
  const blocks = [...comps.values()].sort((a, b) => b.filter((p) => here.has(p.id)).length - a.filter((p) => here.has(p.id)).length);
  const cols = [];
  const at = new Map();
  let ox = GRID_LEFT + 70;
  for (const tree of blocks) {
    const { x, width } = layoutOne(tree);
    for (const p of tree) at.set(p.id, { x: ox + x.get(p.id), y: rowY.get(p.generation) });
    const mine = tree.filter((p) => here.has(p.id));
    const counts = new Map();
    for (const p of mine) counts.set(p.surname || p.name, (counts.get(p.surname || p.name) || 0) + 1);
    const names = [...counts.entries()].sort((a, b) => b[1] - a[1]).map(([n]) => n);
    const label = names.slice(0, 3).join(' · ') + (names.length > 3 ? ' …' : '');
    cols.push({ key: tree[0].id, label, color: dominantColor(mine.length ? mine : tree), x: ox - 60 });
    ox += Math.max(width + TREE_GAP, label.length * 7.5 + 24) + GRID_GAP * 3;
  }
  const rows = gens.map((g) => {
    const ys = real.filter((p) => p.generation === g).map((p) => p.birth_year).filter(Boolean).sort((a, b) => a - b);
    return { gen: g, y: rowY.get(g), label: ys.length ? `≈ ${ys[Math.floor(ys.length / 2)]}` : '' };
  });
  // Traits : pour chaque enfant, une barre juste au-dessus de lui relie ses
  // parents ; l'enfant y monte, chaque parent y descend.
  const lineLinks = [];
  const byChild = new Map();
  for (const [c, a] of edges) {
    if (!byChild.has(c)) byChild.set(c, []);
    byChild.get(c).push(a);
  }
  const rowIndex = new Map();
  for (const [c, ancs] of byChild) {
    const pc = at.get(c);
    const k = rowIndex.get(pc.y) || 0;
    rowIndex.set(pc.y, k + 1);
    const barY = pc.y - GRID_ROW * 0.42 - (k % 4) * 5;
    const xs = ancs.map((a) => at.get(a).x);
    if (ancs.length > 1) lineLinks.push({ d: `M${Math.min(...xs)} ${barY} H${Math.max(...xs)}`, same: true, c, a: ancs[0], color: '#9ca3af' });
    const mid = ancs.length > 1 ? (Math.min(...xs) + Math.max(...xs)) / 2 : xs[0];
    lineLinks.push({ d: `M${pc.x} ${pc.y} V${barY}${mid !== pc.x ? ` H${mid}` : ''}`, same: true, c, a: ancs[0], color: colorOf(byId.value.get(c)) });
    for (const a of ancs) lineLinks.push({ d: `M${at.get(a).x} ${at.get(a).y} V${barY}`, same: true, c, a, color: colorOf(byId.value.get(a)) });
  }
  // Pastilles (parents et enfants nés ailleurs), à leur place dans l'arbre.
  const pills = [...nodes.values()].filter((n) => n.out).map((n) => {
    const place = n.p.birth_place ? shortPlace(n.p.birth_place) : '?';
    const label = place.length > 16 ? `${place.slice(0, 15)}…` : place;
    const asChild = [n.p.father_id, n.p.mother_id].some((pid) => pid && nodes.has(pid));
    const asParent = byChild.size && [...byChild.values()].some((ancs) => ancs.includes(n.p.id));
    return {
      id: n.p.id, ...at.get(n.p.id), label, color: colorOf(n.p), placed: placed(n.p),
      down: asChild && !asParent, // seulement un enfant né ailleurs (vers moi)
      title: n.p.birth_place ? `${n.p.name} — ${t('Suivre le fil jusqu’à :place', { place })}` : n.p.name,
      w: label.length * 6.6 + (asChild && !asParent ? 44 : 34),
    };
  });
  return {
    count: real.length,
    width: ox,
    height: GRID_TOP + 14 + (gens.length - 1) * GRID_ROW + 40,
    cols,
    rows,
    links: lineLinks,
    dots: real.map((p) => ({ p, ...at.get(p.id) })),
    pills,
    showCross: true,
  };
});

// ---- Ordinateur : grille posée sur la ville --------------------------------
// Elle se ferme d'elle-même (en fondu) si l'on dézoome ou s'éloigne. Les
// parents et enfants nés ailleurs : un fil de la personne jusqu'au bord, vers
// une pastille au nom du lieu ; un clic suit le fil jusque-là.
const overlay = ref(null);
const anchor = ref({ x: 0, y: 0 });
const placeOnMap = computed(() => !!placeView.value && props.docked);
const PLACE_ZOOM = 14; // la ville et ses rues
// Contenu gardé pendant le fondu de fermeture (placeView est déjà vide).
const card2 = ref(null);
watch([placeView, () => placeGrid.value], () => {
  if (placeView.value && placeGrid.value) card2.value = { grid: placeGrid.value, place: placeView.value.place };
});
// Place offerte à la grille : 80 % de la carte ; la grille est agrandie
// d'autant (1,2 à 1,7 fois : texte lisible), le défilement prend le relais.
const room = ref({ w: 900, h: 600 });
const gridScale = computed(() => {
  const g = card2.value?.grid;
  if (!g) return 1;
  const f = Math.min((room.value.w - 40) / g.width, (room.value.h - 130) / g.height, 1.7);
  return Math.max(1.2, Math.round(f * 100) / 100);
});
function measureRoom() {
  const size = props.map.getSize();
  room.value = { w: Math.round(size.x * 0.8), h: Math.round(size.y * 0.8) };
}
function placeAnchor() {
  if (!placeOnMap.value) return;
  const pt = props.map.latLngToContainerPoint(placeView.value.latlng);
  anchor.value = { x: pt.x, y: pt.y };
}
// Suivre le fil : la grille se ferme, la carte va jusqu'au lieu ; un lieu
// regroupé y ouvre sa grille, un ancêtre seul sa petite fiche.
// Long vol d'un lieu à l'autre : seulement le fond de carte. Les fils et les
// points, agrandis par le zoom jusqu'à être redessinés, traverseraient l'écran.
function glide(latlng, zoom, duration) {
  const el = props.map.getContainer();
  el.classList.add('ml-origins-glide');
  props.map.once('moveend', () => setTimeout(() => el.classList.remove('ml-origins-glide'), 120));
  props.map.flyTo(latlng, zoom, { duration });
}

// Téléphone et tablette : le temps du voyage, seulement la carte ; à
// l'arrivée, une petite fiche (les arbres du lieu, sur demande).
const travelling = ref(false);
const arrival = ref(null); // { person, place, count, latlng, ids }
let halo = null;
function travelTo(target, latlng) {
  const here = people.value.filter((p) => placed(p) && inSide(p) && p.latitude === target.latitude && p.longitude === target.longitude);
  placeView.value = null;
  arrival.value = null;
  // Le fil en cours ne montre que son chemin : le lieu d'arrivée doit exister sur la carte.
  walk.value = null;
  travelling.value = true;
  halo?.remove();
  const arrive = () => {
    if (!alive || !travelling.value) return;
    travelling.value = false;
    arrival.value = { person: target, place: shortPlace(target.birth_place), count: here.length, latlng, ids: here.map((p) => p.id) };
    halo = L.marker(latlng, { interactive: false, keyboard: false, icon: L.divIcon({ className: 'ml-origins-halo', html: '<i></i>', iconSize: [0, 0] }) }).addTo(props.map);
  };
  nextTick(() => {
    props.map.once('moveend', () => setTimeout(arrive, 250));
    glide(latlng, 12, 1.4);
  });
}
function openArrival() {
  const { place, ids, latlng, person } = arrival.value;
  arrival.value = null;
  placeView.value = { place, ids, latlng };
  nextTick(() => { pickedId.value = person.id; });
}
watch(arrival, (v) => { if (!v) { halo?.remove(); halo = null; } });

function followTo(target) {
  const latlng = L.latLng(target.latitude, target.longitude);
  if (!props.docked) { travelTo(target, latlng); return; }
  placeView.value = null;
  props.map.once('moveend', () => setTimeout(() => openAt(latlng, target.id), 120));
  glide(latlng, Math.min(props.map.getMaxZoom() || 18, PLACE_ZOOM), 1.2);
}
function openAt(latlng, personId) {
  const group = [...shown.value].map((id) => byId.value.get(id))
    .filter((p) => p && placed(p) && p.latitude === latlng.lat && p.longitude === latlng.lng);
  if (group.length >= CLUSTER_MIN) {
    placeView.value = { place: shortPlace(group[0].birth_place), ids: group.map((p) => p.id), latlng };
    nextTick(() => { pickedId.value = personId; });
  } else {
    markerOf.get(personId)?.openPopup();
  }
}
watch(placeOnMap, (v) => {
  props.map.getContainer().classList.toggle('ml-origins-dim', v);
  if (v) { measureRoom(); placeAnchor(); }
});
watch(placeView, () => placeAnchor());
const onMapMove = () => placeAnchor();
// Dézoomer ou s'éloigner de la ville : la grille se ferme (en fondu).
const onMapSettle = () => {
  if (!placeOnMap.value) return;
  const pt = props.map.latLngToContainerPoint(placeView.value.latlng);
  const size = props.map.getSize();
  const far = pt.x < 0 || pt.y < 0 || pt.x > size.x || pt.y > size.y;
  if (props.map.getZoom() < Math.min(props.map.getMaxZoom() || 18, PLACE_ZOOM) - 1 || far) placeView.value = null;
};
const onMapClick = () => { if (placeOnMap.value) placeView.value = null; };
const onEsc = (e) => { if (e.key === 'Escape' && placeView.value) placeView.value = null; };


// Place prise en bas par le panneau (aucune quand il est dans la colonne).
const panelRoom = () => (props.docked ? 50 : (card.value?.offsetHeight || 0) + 48);

// Centrer un lieu dans la partie visible de la carte (au-dessus du panneau).
function flyToVisible(latlng, zoom) {
  const below = panelRoom();
  const target = props.map.unproject(props.map.project(latlng, zoom).add([0, below / 2]), zoom);
  props.map.flyTo(target, zoom, { duration: 0.8 });
}

function focusOn(p) {
  if (placed(p)) flyToVisible(L.latLng(p.latitude, p.longitude), Math.max(props.map.getZoom(), 9));
  else toast.info(t('Lieu de naissance inconnu pour :name.', { name: p.name }));
}

// Fiches montrées : tout, une branche, ou une lignée (un nom de famille, et moi).
const shown = computed(() => {
  // Remonter le fil : seulement le chemin parcouru.
  if (walk.value) return new Set(walk.value);
  // Branche : le chemin de moi jusqu'à l'ancêtre, puis toute son ascendance.
  if (branch.value) return new Set([...pathTo(branch.value), ...ancestorsOf(branch.value)]);
  if (surnameFilter.value) {
    return new Set(people.value.filter((p) => inSide(p) && (p.id === meId.value || surnameKey(p.surname) === surnameFilter.value)).map((p) => p.id));
  }
  return new Set(people.value.filter(inSide).map((p) => p.id));
});

// Premiers ancêtres situés en remontant depuis un parent (un parent sans lieu
// est « traversé » vers ses propres parents).
function placedAbove(id, set, depth = 0) {
  const p = byId.value.get(id);
  if (!p || depth > 20 || !set.has(id)) return [];
  if (placed(p)) return [p];
  return [p.father_id, p.mother_id].filter(Boolean).flatMap((pid) => placedAbove(pid, set, depth + 1));
}

const escapeHtml = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

// Dessins asynchrones : seul le dernier demandé compte, et rien après la
// sortie du mode (sinon un calque orphelin reste sur la carte).
let drawSeq = 0;
let alive = true;
let fitting = false;
/** Boîte qui garde les points entre les quantiles f et 1 − f, en latitude et en longitude. */
function coreBox(points, f) {
  const q = (values) => {
    const v = [...values].sort((x, y) => x - y);
    return [v[Math.floor((v.length - 1) * f)], v[Math.ceil((v.length - 1) * (1 - f))]];
  };
  const [s, n] = q(points.map((p) => p[0]));
  const [w, e] = q(points.map((p) => p[1]));
  return [[s, w], [n, e]];
}

async function draw({ refit = true, animate = refit } = {}) {
  const seq = ++drawSeq;
  // Le panneau doit être affiché pour qu'on sache quelle place il prend.
  await nextTick();
  if (!alive || seq !== drawSeq) return;
  if (layer) layer.remove();
  layer = L.layerGroup().addTo(props.map);
  markerOf.clear();
  const set = shown.value;
  const list = people.value.filter((p) => set.has(p.id));
  if (refit) {
    const pts0 = list.filter(placed).map((p) => [p.latitude, p.longitude]);
    props.map.invalidateSize();
    const below0 = panelRoom();
    // Recadrage : le zoom qu'il déclenche ne doit pas relancer un dessin
    // (il effacerait celui-ci et son animation).
    fitting = true;
    // Le cœur de l'ascendance : les plus excentrés de chaque côté (5 % sur
    // téléphone, 2 % ailleurs) sortent du cadrage, visibles en dézoomant.
    const frame = pts0.length >= 20 ? coreBox(pts0, narrow ? 0.05 : 0.02) : pts0;
    if (pts0.length) props.map.fitBounds(L.latLngBounds(frame), { maxZoom: 10, paddingTopLeft: [40, props.docked ? 50 : 96], paddingBottomRight: [props.docked ? 110 : 40, below0], animate: false });
    fitting = false;
  }
  computeOffsets(list);

  // Fils : de chaque enfant situé vers ses premiers ancêtres situés, à la
  // couleur de leur nom ; en arc (comme des racines), plus fins et plus
  // pâles en remontant les générations.
  // Beaucoup d'ancêtres d'un lieu à l'autre (deux villages voisins sur dix
  // générations) : un seul fil par paire de points, plus épais selon le
  // nombre de liens, à la couleur du nom le plus présent.
  const links = new Map();
  for (const child of list.filter(placed)) {
    for (const pid of [child.father_id, child.mother_id].filter(Boolean)) {
      for (const parent of placedAbove(pid, set)) {
        if (pos(parent).equals(pos(child))) continue;
        const k = `${pos(child).lat},${pos(child).lng}|${pos(parent).lat},${pos(parent).lng}`;
        const link = links.get(k);
        if (link) {
          link.parents.push(parent);
          link.dashed = link.dashed && pid !== parent.id;
        } else {
          links.set(k, { child, parent, parents: [parent], side: pid === child.father_id ? 1 : -1, dashed: pid !== parent.id });
        }
      }
    }
  }
  const lines = [];
  for (const { child, parent, parents, side, dashed } of links.values()) {
    const n = parents.length;
    const g = Math.min(...parents.map((p) => p.generation));
    const samePlace = parent.latitude === child.latitude && parent.longitude === child.longitude;
    const line = L.polyline(samePlace ? [pos(child), pos(parent)] : route(child, parent, side), {
      color: n > 1 ? dominantColor(parents) : colorOf(parent),
      weight: (samePlace ? 1.6 : Math.max(1.3, 4.6 - g * 0.32)) + (n > 1 ? Math.min(5, Math.log2(n) * 1.4) : 0),
      opacity: Math.max(0.4, 0.92 - g * 0.04),
      dashArray: dashed ? '5 7' : null,
      lineCap: 'round',
      // Branche choisie : un léger flux glisse vers moi le long du fil.
      className: (branch.value || walk.value) && !dashed ? 'ml-origins-flow' : '',
    })
      .bindTooltip(escapeHtml(n > 1
        ? `${shortPlace(child.birth_place)} → ${shortPlace(parent.birth_place)} : ${tc(':count lien|:count liens', n)}`
        : parent.name), { sticky: true })
      .addTo(layer);
    if (n === 1) line.on('click', () => { branch.value = parent.id; });
    // Sens du mouvement : de l'ancêtre vers l'enfant (vers moi).
    const chevron = chevronFor(line.getLatLngs(), colorOf(parent), Math.min(1, 0.92 - g * 0.04 + 0.2));
    if (chevron) chevron.addTo(layer);
    lines.push({ line, g, dashed });
  }
  if (animate) grow(lines, list);

  // Points : un par lieu, avec toutes les naissances de ce lieu.
  const places = new Map();
  for (const p of list.filter(placed)) {
    // Chacun son point (écarté s'il partage son lieu), sauf un lieu
    // regroupé en badge.
    const k = clustered.has(p.id) ? `${p.latitude},${p.longitude}` : p.id;
    if (!places.has(k)) places.set(k, []);
    places.get(k).push(p);
  }
  const badges = badgeStyles([...places.values()].filter((g) => g.length > 1));
  for (const group of places.values()) {
    group.sort((a, b) => a.generation - b.generation);
    const first = group[0];
    const isMe = group.some((p) => p.id === meId.value);
    const isCluster = group.length > 1;
    const color = isCluster ? dominantColor(group) : colorOf(first);
    const marker = isCluster
      ? L.marker(pos(first), {
          icon: L.divIcon({
            className: `ml-origins-g${Math.min(first.generation, 30)}`,
            html: badges.get(group) === 'mini'
              ? `<div style="width:13px;height:13px;margin:7px;border-radius:999px;background:${color};border:2px solid #fff;box-shadow:0 1px 3px rgba(0,0,0,.35)"></div>`
              : badges.get(group) === 'dot'
              ? `<div style="display:grid;place-items:center;width:26px;height:26px;border-radius:999px;background:${color};border:2px solid #fff;box-shadow:0 2px 6px rgba(0,0,0,.3);font:700 11px/1 system-ui,sans-serif;color:#fff">${group.length}</div>`
              : `<div style="display:flex;align-items:center;gap:4px;padding:2px 8px 2px 3px;border-radius:999px;background:#fff;border:2px solid ${color};box-shadow:0 2px 6px rgba(0,0,0,.25);font:600 12px/1.2 system-ui,sans-serif;color:#1f2937;white-space:nowrap"><span style="display:inline-grid;place-items:center;min-width:20px;height:20px;border-radius:999px;background:${color};color:#fff;font-size:11px">${group.length}</span>${escapeHtml(shortPlace(first.birth_place))}</div>`,
            iconSize: null,
            iconAnchor: [14, 14],
          }),
          riseOnHover: true,
          zIndexOffset: badges.get(group) === 'mini' ? -1000 : group.length * 20,
        }).addTo(layer)
      : L.circleMarker(pos(first), {
      className: `ml-origins-g${Math.min(first.generation, 30)}`,
      // Plus on remonte, plus le point est petit.
      radius: isMe ? 10 : Math.max(4, 8 - first.generation * 0.4),
      color: '#ffffff', weight: 2.5, fillColor: colorOf(first), fillOpacity: 1,
    }).addTo(layer);
    if (!isCluster) { marker.bringToFront(); markerOf.set(first.id, marker); }
    // Écran tactile, zoom quartier : le nom de famille de naissance (celui de
    // la légende et de la couleur) et l'année, à côté du point.
    if (!isCluster && touch && props.map.getZoom() >= LABEL_ZOOM) {
      marker.bindTooltip(escapeHtml(`${first.surname || first.name}${first.birth_year ? ` ${first.birth_year}` : ''}`), {
        permanent: true, direction: 'right', offset: [6, 0], className: 'ml-origins-label',
      });
    }
    const label = escapeHtml(t('Voir sa branche'));
    const rows = group.map((p) => `<li style="margin:2px 0"><a href="/people/${p.id}" class="font-semibold">${escapeHtml(p.name)}</a>${years(p) ? ` <span style="opacity:.7">(${years(p)})</span>` : ''}${p.id === meId.value ? '' : `<br><button type="button" data-branch="${p.id}" style="font-size:12px;color:#b45309;text-decoration:underline">${label}</button>`}</li>`).join('');
    const body = `<ul style="margin:0;padding-left:16px;max-height:220px;overflow-y:auto">${rows}</ul>`;
    // Un lieu regroupé s'ouvre en grille dans le panneau (plus de place
    // qu'une popup, sur ordinateur comme sur téléphone).
    if (isCluster) {
      marker.on('click', () => {
        const latlng = L.latLng(first.latitude, first.longitude);
        const view = { place: shortPlace(first.birth_place), ids: group.map((p) => p.id), latlng };
        if (!props.docked) { arrival.value = null; placeView.value = view; return; }
        // Ordinateur : zoom au plus près de la ville, puis la grille s'y pose.
        props.map.once('moveend', () => { placeView.value = view; });
        glide(latlng, Math.min(props.map.getMaxZoom() || 18, PLACE_ZOOM), 0.8);
      });
      marker.bindTooltip(escapeHtml(`${shortPlace(first.birth_place)} : ${tc(':count ancêtre|:count ancêtres', group.length)}`), { direction: 'top', offset: [0, -6] });
      continue;
    }
    marker.bindPopup(`<div style="min-width:200px;max-width:min(300px, calc(100vw - 72px))"><div style="font-weight:600;margin-bottom:4px">${escapeHtml(first.birth_place)}</div>${body}</div>`, {
      maxWidth: Math.min(320, window.innerWidth - 48),
      // La bulle reste entre le sélecteur de vues et le panneau.
      autoPanPaddingTopLeft: [12, props.docked ? 12 : 86],
      autoPanPaddingBottomRight: [12, props.docked ? 12 : panelRoom() + 10],
    });
    marker.on('popupopen', (e) => {
      e.popup.getElement()?.querySelectorAll('[data-branch]').forEach((btn) => {
        btn.addEventListener('click', () => { branch.value = btn.dataset.branch; props.map.closePopup(); });
      });
    });
    if (!marker.getTooltip()) marker.bindTooltip(escapeHtml(isCluster ? `${shortPlace(first.birth_place)} : ${tc(':count ancêtre|:count ancêtres', group.length)}` : first.name), { direction: 'top', offset: [0, -6] });
  }

}


// Lieux regroupés : le nom de la ville quand il tient sans rien recouvrir (les
// plus peuplés d'abord), sinon le nombre seul ; le nom reste au survol et
// revient en zoomant. Collé à un voisin : un simple point.
function badgeStyles(groups) {
  const styles = new Map();
  const taken = [];
  const hits = (r) => taken.some((t) => r[0] < t[2] && t[0] < r[2] && r[1] < t[3] && t[1] < r[3]);
  for (const g of [...groups].sort((a, b) => b.length - a.length)) {
    const pt = props.map.latLngToContainerPoint(pos(g[0]));
    const full = [pt.x - 16, pt.y - 16, pt.x + 26 + shortPlace(g[0].birth_place).length * 7.2, pt.y + 16];
    const small = [pt.x - 13, pt.y - 13, pt.x + 13, pt.y + 13];
    const style = !hits(full) ? 'named' : !hits(small) ? 'dot' : 'mini';
    styles.set(g, style);
    if (style !== 'mini') taken.push(style === 'named' ? full : small);
  }
  return styles;
}

// Chevron au milieu d'un fil (points de l'enfant vers le parent), pointé
// vers l'enfant ; rien pour un fil trop court à l'écran.
function chevronFor(latlngs, color, opacity) {
  const pts = latlngs.map((ll) => props.map.latLngToContainerPoint(ll));
  let total = 0;
  for (let i = 1; i < pts.length; i++) total += pts[i].distanceTo(pts[i - 1]);
  if (total < 46) return null;
  let walked = 0;
  for (let i = 1; i < pts.length; i++) {
    const seg = pts[i].distanceTo(pts[i - 1]);
    if (walked + seg >= total / 2) {
      const f = seg ? (total / 2 - walked) / seg : 0;
      const at = L.point(pts[i - 1].x + (pts[i].x - pts[i - 1].x) * f, pts[i - 1].y + (pts[i].y - pts[i - 1].y) * f);
      // Du parent (pts[i]) vers l'enfant (pts[i - 1]).
      const angle = Math.atan2(pts[i - 1].y - pts[i].y, pts[i - 1].x - pts[i].x) * 180 / Math.PI;
      return L.marker(props.map.containerPointToLatLng(at), {
        interactive: false,
        keyboard: false,
        icon: L.divIcon({
          className: 'ml-origins-chevron',
          html: `<svg width="14" height="14" viewBox="-7 -7 14 14" style="transform:rotate(${angle}deg);opacity:${opacity}"><path d="M-3.5 -4.5 L3 0 L-3.5 4.5" fill="none" stroke="${color}" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"/></svg>`,
          iconSize: [14, 14],
          iconAnchor: [7, 7],
        }),
      });
    }
    walked += seg;
  }
  return null;
}

// « Cocheren, 57800, Moselle… » → « Cocheren ».
const shortPlace = (place) => String(place || '').split(',')[0].trim();
// Couleur du nom le plus présent parmi les naissances d'un lieu.
function dominantColor(group) {
  const n = new Map();
  for (const p of group) n.set(surnameKey(p.surname), (n.get(surnameKey(p.surname)) || 0) + 1);
  const top = [...n.entries()].sort((a, b) => b[1] - a[1])[0][0];
  return colors.value.get(top) || '#64748b';
}

// Fil entre deux lieux : s'il part (ou arrive) d'un mini-arbre, il en sort
// d'abord à l'horizontale par le côté tourné vers l'autre lieu, pour ne pas
// traverser les autres points de l'arbre ; puis l'arc.
function route(child, parent, side) {
  const a = pos(child);
  const b = pos(parent);
  const pa = props.map.latLngToContainerPoint(a);
  const pb = props.map.latLngToContainerPoint(b);
  // Sortie d'un mini-arbre : un demi-cran vers le haut ou le bas (dans le
  // couloir libre entre deux rangées), puis à l'horizontale jusqu'au bord de
  // l'arbre du côté de l'autre lieu. Renvoie les points, du nœud au bord.
  // Chaque fil a son propre couloir : décalé de quelques pixels par fil
  // déjà passé par le même couloir du même arbre (et sa propre sortie).
  const exit = (id, from, toward) => {
    const e = treeEdges.get(id);
    if (!e) return null;
    const up = toward.y < from.y;
    const left = toward.x < from.x;
    const laneY = Math.round(from.y + (up ? -e.row / 2 : e.row / 2));
    const k = (e.lanes[`${laneY}|${left}`] = (e.lanes[`${laneY}|${left}`] ?? -1) + 1);
    const step = Math.min(5, e.row / 8);
    const y = laneY + (k % 2 ? 1 : -1) * Math.ceil(k / 2) * step;
    const out = (e.exits[left ? 'l' : 'r'] = (e.exits[left ? 'l' : 'r'] ?? -1) + 1);
    const x = left ? e.left - 8 - out * 5 : e.right + 8 + out * 5;
    // Plusieurs fils d'une même personne : départs verticaux côte à côte.
    const n = (e.starts[id] = (e.starts[id] ?? -1) + 1);
    const sx = from.x + (n % 2 ? 1 : -1) * Math.ceil(n / 2) * 4;
    return [L.point(sx, from.y), L.point(sx, y), L.point(x, y)].map((pt) => props.map.containerPointToLatLng(pt));
  };
  const out = exit(child.id, pa, pb);
  const inn = exit(parent.id, pb, pa);
  const start = out ? out[out.length - 1] : a;
  const end = inn ? inn[inn.length - 1] : b;
  return [...(out ? [a, ...out.slice(0, -1)] : []), ...arc(start, end, side), ...(inn ? [...inn.slice(0, -1).reverse(), b] : [])];
}

// Arc entre deux points (courbe de Bézier quadratique, calculée en pixels) :
// le côté du père et celui de la mère se courbent en sens opposés.
function arc(a, b, side) {
  const pa = props.map.latLngToContainerPoint(a);
  const pb = props.map.latLngToContainerPoint(b);
  const dx = pb.x - pa.x;
  const dy = pb.y - pa.y;
  const bend = 0.18 * side;
  const ctrl = L.point((pa.x + pb.x) / 2 - dy * bend, (pa.y + pb.y) / 2 + dx * bend);
  const pts = [];
  for (let i = 0; i <= 24; i++) {
    const t = i / 24;
    const x = (1 - t) ** 2 * pa.x + 2 * (1 - t) * t * ctrl.x + t ** 2 * pb.x;
    const y = (1 - t) ** 2 * pa.y + 2 * (1 - t) * t * ctrl.y + t ** 2 * pb.y;
    pts.push(props.map.containerPointToLatLng(L.point(x, y)));
  }
  return pts;
}

// L'arbre pousse depuis moi : génération après génération, les fils se
// tracent et les points apparaissent, l'année du plus ancien défile.
const growingYear = ref(null);
let growTimers = [];
function grow(lines, list) {
  growTimers.forEach(clearTimeout);
  growTimers = [];
  const reduce = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
  if (reduce) return;
  const STEP = 260;
  const maxGen = Math.max(0, ...list.map((p) => p.generation));
  const yearAt = (g) => list.filter((p) => p.generation === g && p.birth_year).reduce((m, p) => Math.min(m, p.birth_year), Infinity);
  for (const { line, g, dashed } of lines) {
    const el = line.getElement();
    if (!el) continue;
    if (dashed) {
      el.style.opacity = '0';
      growTimers.push(setTimeout(() => { el.style.transition = `opacity ${STEP * 2}ms ease`; el.style.opacity = ''; }, g * STEP));
      continue;
    }
    const len = el.getTotalLength();
    el.style.strokeDasharray = `${len}`;
    el.style.strokeDashoffset = `${len}`;
    growTimers.push(setTimeout(() => {
      el.style.transition = `stroke-dashoffset ${STEP * 1.6}ms ease-out`;
      el.style.strokeDashoffset = '0';
      growTimers.push(setTimeout(() => { el.style.strokeDasharray = ''; el.style.transition = ''; }, STEP * 1.8));
    }, (g - 1) * STEP));
  }
  const root = props.map.getContainer();
  for (let g = 0; g <= maxGen; g++) {
    root.querySelectorAll(`.ml-origins-g${Math.min(g, 30)}`).forEach((el) => { el.style.opacity = '0'; });
    growTimers.push(setTimeout(() => {
      root.querySelectorAll(`.ml-origins-g${Math.min(g, 30)}`).forEach((el) => { el.style.transition = 'opacity 300ms ease'; el.style.opacity = ''; });
      const y = yearAt(g);
      if (Number.isFinite(y)) growingYear.value = y;
    }, g * STEP));
  }
  growTimers.push(setTimeout(() => { growingYear.value = null; }, (maxGen + 2) * STEP + 600));
}

// Fond de carte adouci (tons d'archive) le temps du mode : les couleurs des
// familles ressortent.
function softenTiles(on) {
  const pane = props.map.getPane('tilePane');
  if (!pane) return;
  pane.style.transition = 'filter 400ms ease';
  pane.style.filter = on
    ? (isDark.value ? 'saturate(0.35) brightness(0.8) contrast(0.95)' : 'saturate(0.3) sepia(0.28) brightness(1.04) contrast(0.88)')
    : '';
}

watch(isDark, () => softenTiles(true));

// Les écarts sont en pixels : à refaire quand on zoome (sans recadrer).
const onZoom = () => { if (state.value === 'ready' && !fitting) draw({ refit: false }); };

watch(side, (v) => {
  // Une branche ou une lignée hors du côté choisi n'a plus de sens.
  if (branch.value && !inSide(byId.value.get(branch.value) || {})) branch.value = null;
  if (surnameFilter.value && !legend.value.some((l) => l.key === surnameFilter.value)) surnameFilter.value = null;
  emit('update:side', v);
  if (state.value === 'ready') draw();
});
watch([branch, surnameFilter], () => {
  if (branch.value) surnameFilter.value = null;
  // Une branche ou une lignée choisie remplace le fil en cours.
  if (branch.value || surnameFilter.value) walk.value = null;
  emit('update:branch', branch.value);
  if (state.value === 'ready') draw();
});
watch(surnameFilter, (v) => { if (v) branch.value = null; });

onMounted(async () => {
  props.map.on('zoomend', onZoom);
  props.map.on('move zoom', onMapMove);
  props.map.on('moveend zoomend', onMapSettle);
  props.map.on('click', onMapClick);
  window.addEventListener('keydown', onEsc);
  softenTiles(true);
  try {
    const { data } = await axios.get('/map/origins');
    if (!alive) return;
    people.value = data.people || [];
    meId.value = data.me;
    pending.value = Number(data.pending_places) || 0;
    if (branch.value && !byId.value.has(branch.value)) branch.value = null;
    state.value = placedCount.value ? 'ready' : 'empty';
    if (state.value === 'ready') draw();
    // Téléphone : on part directement de moi, de parent en parent.
    if (state.value === 'ready' && !props.docked && meId.value && byId.value.has(meId.value) && !branch.value) startWalk();
  } catch (e) {
    toast.error(apiError(e, t('Impossible de charger tes origines.')));
    emit('close');
  }
});

onBeforeUnmount(() => {
  alive = false;
  props.map.off('zoomend', onZoom);
  props.map.off('move zoom', onMapMove);
  props.map.off('moveend zoomend', onMapSettle);
  props.map.off('click', onMapClick);
  window.removeEventListener('keydown', onEsc);
  props.map.getContainer().classList.remove('ml-origins-dim', 'ml-origins-glide');
  growTimers.forEach(clearTimeout);
  softenTiles(false);
  halo?.remove();
  if (layer) layer.remove();
});
</script>

<style>
/* Grille posée sur une ville : apparition et fermeture en fondu. */
.ml-place-card { box-shadow: 0 24px 60px -18px rgba(28, 25, 23, .35), 0 6px 18px -8px rgba(28, 25, 23, .2); }
.ml-place-enter-active, .ml-place-leave-active { transition: opacity .32s ease, scale .32s cubic-bezier(.2, .8, .2, 1); }
.ml-place-enter-from, .ml-place-leave-to { opacity: 0; scale: .82; }
/* Le panneau « Mes origines » revient en glissant depuis le bas. */
.ml-card-enter-active { transition: opacity .3s ease, translate .35s cubic-bezier(.2, .8, .2, 1); }
.ml-card-leave-active { transition: opacity .18s ease, translate .18s ease; }
.ml-card-enter-from, .ml-card-leave-to { opacity: 0; translate: 0 24px; }
@media (prefers-reduced-motion: reduce) { .ml-place-enter-active, .ml-place-leave-active, .ml-card-enter-active, .ml-card-leave-active { transition: none; } }
/* Grille posée sur une ville : le reste de la carte s'estompe. */
.ml-origins-dim .leaflet-overlay-pane, .ml-origins-dim .leaflet-marker-pane, .ml-origins-dim .leaflet-tooltip-pane { opacity: .18; transition: opacity .2s; }
/* Branche choisie : tirets qui glissent vers l'enfant (vers moi). */
.leaflet-interactive.ml-origins-flow { stroke-dasharray: 10 8; animation: ml-origins-flow 1.6s linear infinite; }
@keyframes ml-origins-flow { to { stroke-dashoffset: 18; } }
@media (prefers-reduced-motion: reduce) { .leaflet-interactive.ml-origins-flow { animation: none; stroke-dasharray: none; } }
/* Pendant un vol : le fond de carte seul. */
.ml-origins-glide .leaflet-overlay-pane, .ml-origins-glide .leaflet-marker-pane, .ml-origins-glide .leaflet-tooltip-pane, .ml-origins-glide .leaflet-popup-pane { opacity: 0; }
/* Lieu où l'on vient d'arriver en suivant un fil. */
.ml-origins-halo { background: none; border: 0; }
.ml-origins-halo i { position: absolute; left: -30px; top: -30px; width: 60px; height: 60px; border-radius: 50%; border: 4px solid #f59e0b; animation: ml-origins-halo 1.5s ease-out infinite; }
@keyframes ml-origins-halo { from { transform: scale(.35); opacity: 1; } to { transform: scale(1.25); opacity: 0; } }
@media (prefers-reduced-motion: reduce) { .ml-origins-halo i { animation: none; } }
.ml-origins-chevron { background: none; border: 0; pointer-events: none; }
.leaflet-tooltip.ml-origins-label {
  padding: 0 4px;
  border: 0;
  background: rgb(255 255 255 / 0.85);
  box-shadow: none;
  font-size: 10px;
  font-weight: 600;
  color: #1f2937;
}
.leaflet-tooltip.ml-origins-label::before { display: none; }
</style>
