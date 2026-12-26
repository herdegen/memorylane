<template>
  <Head :title="$t('Réseau')" />
  <AppLayout :title="$t('Réseau')">
    <PeopleSegments />
    <div class="app-viewport flex relative">
      <!-- Zone graphe -->
      <div class="relative flex-1 min-w-0 bg-page">
        <svg
          ref="svgRef"
          class="w-full h-full block select-none touch-none"
          role="img"
          :aria-label="$t('Réseau des personnes reliées par les photos')"
          @click="onBackgroundClick"
        >
          <g :transform="transformAttr">
            <!-- Liens -->
            <line
              v-for="e in drawnEdges"
              :key="e.key"
              :x1="e.s.x" :y1="e.s.y" :x2="e.t.x" :y2="e.t.y"
              :stroke-width="e.width"
              :stroke="edgeStroke(e)"
              :class="edgeStroke(e) === 'currentColor' ? 'text-surface-300' : ''"
              :opacity="edgeOpacity(e)"
              stroke-linecap="round"
            />

            <!-- Pas encore dévoilés : un point, en s'approchant un visage -->
            <circle v-for="n in distantNodes" :key="`d${n.id}`" :cx="n.x" :cy="n.y" r="7" :fill="n.color" opacity="0.45" class="cursor-pointer" @click.stop="select(n.id)" />

            <!-- Nœuds -->
            <g
              v-for="n in visibleNodes"
              :key="n.id"
              :style="{ transform: `translate(${n.x}px, ${n.y}px)` }"
              class="cursor-pointer net-node"
              :opacity="nodeOpacity(n)"
              @click.stop="select(n.id)"
            >
              <!-- Une petite photo d'identité ; autre cercle : bord en pointillés -->
              <rect :x="-n.r - 3" :y="-n.r - 3" :width="n.r * 2 + 6" :height="n.r * 2 + 6" rx="3" :fill="n.outside ? 'none' : n.color" :stroke="n.outside ? n.color : 'none'" stroke-width="2.5" :stroke-dasharray="n.outside ? '4 3' : undefined" />
              <rect :x="-n.r" :y="-n.r" :width="n.r * 2" :height="n.r * 2" class="fill-surface-100" />
              <image
                v-if="n.avatar_url"
                :href="`${n.avatar_url}${n.avatar_url.includes('/portrait?') ? '&s=sm' : ''}`"
                :x="-n.r" :y="-n.r" :width="n.r * 2" :height="n.r * 2"
                preserveAspectRatio="xMidYMid slice"
              />
              <text
                v-else
                text-anchor="middle" dominant-baseline="central"
                :font-size="Math.max(10, n.r * 0.7)" font-weight="700"
                class="fill-surface-600"
              >{{ initials(n.name) }}</text>
              <rect
                v-if="n.id === selectedId"
                :x="-n.r - 8" :y="-n.r - 8" :width="n.r * 2 + 16" :height="n.r * 2 + 16" rx="4" fill="none" :stroke="n.color" stroke-width="2"
              />
              <text
                v-if="showLabel(n)"
                :y="n.r + 6 + labelSize"
                text-anchor="middle"
                :font-size="labelSize"
                :font-weight="n.id === selectedId ? 700 : 600"
                class="fill-current text-surface-800"
                paint-order="stroke"
                stroke-width="3"
                stroke-linejoin="round"
                :style="{ stroke: 'var(--color-page)' }"
              >{{ n.is_self ? $t('Moi') : shortName(n.name) }}</text>
            </g>
          </g>
        </svg>

        <!-- En-tête flottant -->
        <div class="absolute top-4 left-4 right-4 flex flex-wrap items-start justify-between gap-3 pointer-events-none">
          <div class="pointer-events-auto bg-white/90 backdrop-blur px-4 py-3 max-sm:p-1 max-w-md">
            <div class="flex items-center gap-3">
              <h1 class="text-display text-2xl text-surface-900" :class="!isFriends && canSeeFamily ? 'max-sm:sr-only' : 'max-sm:text-lg max-sm:px-3'">{{ contextName ? $t('Réseau · :name', { name: contextName }) : $t('Réseau') }}</h1>
              <div v-if="!isFriends && canSeeFamily" class="inline-flex rounded-full border border-surface-200 p-0.5 text-xs font-semibold">
                <Link href="/family-tree" class="px-3 py-1 max-sm:px-4 max-sm:py-2 rounded-chip text-surface-600 hover:text-surface-900">{{ $t('Arbre') }}</Link>
                <span class="px-3 py-1 max-sm:px-4 max-sm:py-2 rounded-chip bg-brand-100 text-brand-800 dark:bg-brand-500/20 dark:text-brand-300">{{ $t('Réseau') }}</span>
              </div>
            </div>
            <p class="text-xs text-surface-500 mt-1 max-sm:hidden">
              {{ $t('Plus deux personnes sont ensemble sur les photos et dans les albums, plus elles sont proches ici. Déplacez-vous pour dévoiler les autres.') }}
            </p>
          </div>

          <div class="pointer-events-auto flex flex-wrap items-center gap-2">
            <div class="relative">
              <input
                v-model="searchQuery"
                type="search"
                :placeholder="$t('Rechercher…')"
                :aria-label="$t('Trouver une personne')"
                class="form-input !py-2 w-56 max-sm:w-36"
              />
              <div
                v-if="searchResults.length"
                class="absolute right-0 z-20 mt-1 w-64 bg-white border border-surface-200 rounded-xl shadow-warm-lg max-h-64 overflow-auto"
              >
                <button
                  v-for="p in searchResults"
                  :key="p.id"
                  type="button"
                  class="w-full text-left px-4 py-2 text-sm text-surface-700 hover:bg-surface-50"
                  @click="pickFromSearch(p.id)"
                >{{ p.name }}</button>
              </div>
            </div>
            <button v-if="selfId && centerId !== selfId" type="button" class="btn-primary h-10" @click="recenter(selfId)">{{ $t('Revenir à moi') }}</button>
          </div>
        </div>

        <!-- Groupes -->
        <div v-if="groups.length || hasOutside" class="absolute left-4 bottom-20 flex flex-wrap gap-2 max-w-[60%] max-md:hidden">
          <!-- Les groupes qui ont leur couleur ; les petits, tous gris, cachaient le dessin. -->
          <button
            v-for="g in groups.slice(0, 6)"
            :key="g.id"
            type="button"
            class="inline-flex items-center gap-2 px-3 py-1.5 rounded-chip bg-white/90 border border-surface-200 text-xs font-semibold text-surface-700 hover:bg-white hover:border-surface-400"
            @click="select(g.lead, true)"
          >
            <span class="w-2.5 h-2.5 rounded-full" :style="{ background: g.color }"></span>
            {{ g.label }}
          </button>
          <div
            v-for="c in otherCircleLegend"
            :key="c.id"
            class="inline-flex items-center gap-2 px-3 py-1.5 rounded-chip bg-white/90 border border-dashed border-surface-400 text-xs font-semibold text-surface-700"
          >
            <span class="w-2.5 h-2.5 rounded-full border-2 border-dashed" :style="{ borderColor: c.color }"></span>
            {{ c.label }}
          </div>
        </div>

        <!-- Zoom -->
        <div class="absolute right-4 bottom-20 flex flex-col rounded-xl overflow-hidden border border-surface-200 bg-white shadow-warm-sm">
          <button type="button" class="w-11 h-11 text-xl text-surface-700 hover:bg-surface-50" :aria-label="$t('Zoomer')" @click="zoomBy(1.4)">+</button>
          <button type="button" class="w-11 h-11 text-xl text-surface-700 hover:bg-surface-50 border-t border-surface-200" :aria-label="$t('Dézoomer')" @click="zoomBy(1 / 1.4)">−</button>
          <button type="button" class="w-11 h-11 text-surface-700 hover:bg-surface-50 border-t border-surface-200 flex items-center justify-center" :aria-label="$t('Tout afficher')" @click="fitView(true)">
            <svg class="w-5 h-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" d="M4 9V4h5M20 9V4h-5M4 15v5h5M20 15v5h-5" /></svg>
          </button>
        </div>

        <!-- Frise des années -->
        <div v-if="yearSteps.length > 1" class="absolute left-4 right-4 bottom-8 sm:bottom-4 flex items-center gap-3 bg-white/90 backdrop-blur border border-surface-200 rounded-2xl px-4 py-2 shadow-warm-sm">
          <span class="text-xs font-semibold text-surface-600 whitespace-nowrap max-sm:hidden">{{ $t('Le réseau en') }}</span>
          <div ref="yearsEl" class="flex-1 flex gap-1.5 overflow-x-auto">
            <button
              v-for="y in yearSteps"
              :key="y.value ?? 'now'"
              type="button"
              class="flex-1 min-w-max px-3.5 h-9 rounded-chip text-xs font-semibold border transition-colors"
              :class="yearLimit === y.value
                ? 'border-brand-500 bg-brand-100 text-brand-800 dark:bg-brand-500/20 dark:text-brand-300'
                : 'border-surface-200 bg-white text-surface-600 hover:text-surface-900'"
              :aria-pressed="yearLimit === y.value"
              @click="yearLimit = y.value"
            >{{ y.label }}</button>
          </div>
        </div>

        <!-- Téléphone : le mode d'emploi, tant que rien n'est choisi -->
        <p v-if="!loading && rawEdges.length && !selected" class="md:hidden absolute left-4 right-20 bottom-24 sm:bottom-20 text-sm text-surface-700 pointer-events-none">
          <span class="inline-block px-3 py-1.5 rounded-2xl bg-white/90">{{ $t('Touchez un visage pour voir avec qui il est en photo.') }}</span>
        </p>

        <!-- États -->
        <div v-if="loading" class="absolute inset-0 flex items-center justify-center text-surface-500 pointer-events-none">{{ $t('Chargement du réseau…') }}</div>
        <div v-else-if="!rawEdges.length" class="absolute inset-0 flex items-center justify-center p-8">
          <div class="max-w-md text-center bg-white border border-surface-200 rounded-2xl p-8 shadow-warm-sm">
            <h2 class="text-display text-xl text-surface-900 mb-2">{{ $t('Pas encore de liens') }}</h2>
            <p class="text-sm text-surface-600">
              {{ $t('Le réseau se dessine tout seul à partir des photos où plusieurs personnes sont identifiées. Identifiez des visages sur vos photos pour le voir apparaître.') }}
            </p>
          </div>
        </div>
      </div>

      <!-- Panneau personne : colonne (desktop), feuille du bas (mobile) -->
      <aside
        v-if="!loading && rawEdges.length"
        class="bg-white border-surface-200 overflow-y-auto
               md:w-80 md:border-l md:p-5 md:static
               max-md:fixed max-md:inset-x-0 max-md:bottom-0 max-sm:bottom-[calc(4rem+env(safe-area-inset-bottom))] max-md:z-30 max-md:max-h-[60vh]
               max-md:rounded-t-2xl max-md:border-t max-md:shadow-warm-lg max-md:p-4
               max-md:transition-transform max-md:duration-300"
        :class="selected ? 'max-md:translate-y-0' : 'max-md:translate-y-full'"
      >
        <template v-if="selected">
          <div class="md:hidden w-10 h-1 rounded-full bg-surface-300 mx-auto mb-3"></div>
          <div class="flex items-center gap-3">
            <img
              v-if="selected.avatar_url"
              :src="selected.avatar_url"
              :alt="selected.name"
              class="w-16 h-20 rounded-chip object-cover border-[3px]"
              :style="{ borderColor: selected.color }"
            />
            <div
              v-else
              class="w-16 h-20 rounded-chip flex items-center justify-center text-xl font-bold text-white"
              :style="{ background: selected.color }"
            >{{ initials(selected.name) }}</div>
            <div class="min-w-0 flex-1">
              <div class="text-display text-xl text-surface-900 truncate">{{ selected.is_self ? $t(':name (moi)', { name: selected.name }) : selected.name }}</div>
              <div class="flex items-center gap-1.5 text-xs text-surface-600">
                <span class="w-2 h-2 rounded-full" :style="{ background: selected.color }"></span>
                {{ selected.outside ? $t('Autre cercle') : selected.groupLabel }}
              </div>
            </div>
            <button type="button" class="md:hidden p-2 text-surface-500" :aria-label="$t('Fermer')" @click="selectedId = null">
              <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" /></svg>
            </button>
          </div>

          <div class="grid grid-cols-2 gap-2 mt-4">
            <div class="rounded-xl bg-surface-100 p-3">
              <div class="text-xl font-bold text-surface-900">{{ withSelfWeight ?? selected.photos }}</div>
              <div class="text-xs text-surface-600">{{ withSelfWeight !== null ? $t('photos avec vous') : $t('photos') }}</div>
            </div>
            <div class="rounded-xl bg-surface-100 p-3">
              <div class="text-xl font-bold text-surface-900">{{ metWithSelf ?? selected.first_year ?? '—' }}</div>
              <div class="text-xs text-surface-600">{{ metWithSelf ? $t('année de rencontre') : $t('première photo') }}</div>
            </div>
          </div>

          <p v-if="selected.restricted" class="mt-4 text-xs text-surface-500 bg-surface-100 rounded-lg px-3 py-2">
            {{ $t("Cette personne fait partie d'un autre cercle : vous voyez son nom parce que vous partagez des photos, mais pas sa fiche.") }}
          </p>

          <HowWeMetPanel
            v-if="selfId && !selected.is_self && !selected.restricted"
            :key="selected.id"
            :person-id="selected.id"
            class="mt-5"
          />

          <div v-if="topLinks.length" class="mt-5">
            <div class="text-xs font-semibold text-surface-600 mb-1">{{ $t('Liens les plus forts') }}</div>
            <button
              v-for="l in topLinks"
              :key="l.id"
              type="button"
              class="w-full flex items-center gap-2.5 p-1.5 rounded-lg hover:bg-surface-50 text-left"
              @click="select(l.id, true)"
            >
              <img v-if="l.avatar_url" :src="l.avatar_url" alt="" class="w-8 h-8 rounded-chip object-cover" loading="lazy" decoding="async" />
              <span v-else class="w-8 h-8 rounded-chip flex items-center justify-center text-[11px] font-bold text-white" :style="{ background: l.color }">{{ initials(l.name) }}</span>
              <span class="flex-1 text-sm font-semibold text-surface-800 truncate">{{ l.is_self ? $t('Moi') : l.name }}</span>
              <span class="text-xs text-surface-500">{{ $tc(':count photo|:count photos', l.weight) }}</span>
            </button>
          </div>

          <div v-if="togetherFor" class="mt-5">
            <div class="text-xs font-semibold text-surface-600 mb-2">{{ $t('Photos avec vous') }}</div>
            <div v-if="togetherLoading" class="text-xs text-surface-500">{{ $t('Chargement…') }}</div>
            <div v-else-if="together.length" class="grid grid-cols-3 gap-1 rounded-xl overflow-hidden">
              <Link
                v-for="m in together"
                :key="m.id"
                :href="`/media/${m.id}`"
                class="block aspect-square bg-surface-200"
              >
                <img :src="m.thumbnail_url" alt="" loading="lazy" class="w-full h-full object-cover" />
              </Link>
            </div>
            <div v-else class="text-xs text-surface-500">{{ $t('Aucune photo visible ensemble.') }}</div>
          </div>

          <!-- Hors du cercle mais fiche visible (ex. la femme d'un ami) : l'ajouter -->
          <div v-if="selected.outside && !selected.restricted" class="mt-5">
            <PersonCircles :person-id="selected.id" :person-name="selected.name" @changed="reloadGraph" />
          </div>

          <div class="flex gap-2 mt-5">
            <Link v-if="!selected.restricted" :href="`/people/${selected.id}`" class="btn btn-primary flex-1">{{ $t('Voir la fiche') }}</Link>
            <button type="button" class="btn btn-secondary flex-1" @click="recenter(selected.id)">{{ $t('Mettre au centre') }}</button>
          </div>
        </template>
        <div v-else class="max-md:hidden text-sm text-surface-500">
          <div class="text-display text-lg text-surface-900 mb-2">{{ $t('Une personne, ses liens') }}</div>
          {{ $t("Cliquez sur une personne pour voir avec qui elle apparaît le plus, et vos photos ensemble. L'épaisseur d'un lien suit le nombre de photos communes ; les couleurs regroupent les personnes souvent photographiées ensemble.") }}
        </div>
      </aside>
    </div>
  </AppLayout>
</template>

<script setup>
import { ref, shallowRef, computed, watch, onMounted, onBeforeUnmount, nextTick } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import PeopleSegments from '@/Components/PeopleSegments.vue';
import axios from 'axios';
import { zoom as d3zoom, zoomIdentity } from 'd3-zoom';
import { select as d3select } from 'd3-selection';
import Graph from 'graphology';
import louvain from 'graphology-communities-louvain';
import { NEAREST, photoLayout } from '@/utils/photoNetwork';
import { searchPeople } from '@/utils/personSearch';
import { useCircle } from '@/Composables/useCircle';
import HowWeMetPanel from '@/Components/HowWeMetPanel.vue';
import PersonCircles from '@/Components/PersonCircles.vue';
import { t } from '@/i18n';

const { isFriends, canSeeFamily } = useCircle();

// Palette des groupes : teintes distinctes ET de luminosités différentes,
// lisibles en clair comme en sombre. Au-delà : gris neutre.
const PALETTE = ['#2563eb', '#7c3aed', '#0d9488', '#c2410c', '#db2777', '#65a30d', '#0891b2', '#a16207'];
const NEUTRAL = '#78716c';
const SELF_COLOR = '#b45309';
// Îlots des autres cercles d'amis : teintes distinctes de PALETTE.
const OTHER_PALETTE = ['#9333ea', '#e11d48', '#0369a1', '#4d7c0f', '#b45309', '#475569'];

const svgRef = ref(null);
const yearsEl = ref(null);
const loading = ref(true);
const nodes = shallowRef([]);   // nœuds positionnés { id, name, x, y, r, color, group, ... }
const rawEdges = shallowRef([]);
const groups = ref([]);
const otherCircleLegend = ref([]);
const contextName = ref(null);
const selfId = ref(null);
const selectedId = ref(null);
const yearLimit = ref(null);     // null = aujourd'hui (tout)
const transform = ref(zoomIdentity);
const searchQuery = ref('');
const together = ref([]);
const togetherLoading = ref(false);

let zoomBehavior = null;
let byId = {};
let apiNodes = [];
const centerId = ref(null);
const keptLinks = shallowRef([]);

const transformAttr = computed(() => `translate(${transform.value.x},${transform.value.y}) scale(${transform.value.k})`);

// ---------------------------------------------------------------------------
// Chargement + mise en page (une seule fois : positions stables, la frise et
// le filtre « album » masquent sans recalculer)
// ---------------------------------------------------------------------------

async function fetchGraph() {
  const { data } = await axios.get('/network/data');
  selfId.value = data.self_id;
  totalPhotos.value = data.photo_count ?? 0;
  contextName.value = data.context?.kind === 'friends' ? data.context.name : null;
  apiNodes = data.nodes;
  rawEdges.value = data.edges;
  centerId.value ??= data.self_id ?? mostSeen(data.nodes);
  layout();
}

// Une autre personne au centre : la carte se redessine autour d'elle.
function recenter(id) {
  centerId.value = id;
  selectedId.value = null;
  layout();
  nextTick(() => startView(true));
}
const mostSeen = (list) => list.reduce((best, n) => (n.photos > (best?.photos ?? -1) ? n : best), null)?.id ?? null;

// Après l'ajout d'une fiche au cercle : elle passe du pourtour au centre.
async function reloadGraph() {
  const keep = selectedId.value;
  await fetchGraph();
  selectedId.value = byId[keep] ? keep : null;
}

onMounted(async () => {
  try {
    await fetchGraph();
  } finally {
    loading.value = false;
  }
  await nextTick();
  setupZoom();
  startView();
  // « Aujourd'hui » est au bout de la frise : visible d'emblée.
  if (yearsEl.value) yearsEl.value.scrollLeft = yearsEl.value.scrollWidth;
  window.addEventListener('resize', onResize);

  // « Voir dans le réseau » depuis une fiche : ?focus={id} sélectionne et centre.
  const focus = new URLSearchParams(window.location.search).get('focus');
  if (focus && (byId[focus])) select(focus, true);
});

onBeforeUnmount(() => window.removeEventListener('resize', onResize));

// Un téléphone « redimensionne » dès que le clavier s'ouvre : on ne perd pas la vue.
let lastWidth = window.innerWidth;
function onResize() {
  if (window.innerWidth === lastWidth) return;
  lastWidth = window.innerWidth;
  startView();
}

// Générateur pseudo-aléatoire seedé : groupes stables d'une visite à l'autre.
function mulberry32(seed) {
  return function () {
    seed |= 0; seed = (seed + 0x6d2b79f5) | 0;
    let t = Math.imul(seed ^ (seed >>> 15), 1 | seed);
    t = (t + Math.imul(t ^ (t >>> 7), 61 | t)) ^ t;
    return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
  };
}

function layout() {
  const apiEdges = rawEdges.value;
  const center = centerId.value;

  // Groupes (Louvain) sur les liens photo, SANS la fiche « moi » : reliée à
  // presque tout le monde, elle fusionnerait les groupes.
  // Les personnes d'autres cercles ne participent pas aux groupes : elles
  // sont regroupées par leur propre cercle (îlots autour du cercle courant).
  const g = new Graph({ type: 'undirected' });
  apiNodes.forEach((n) => { if (n.id !== center && !n.outside) g.addNode(n.id); });
  apiEdges.forEach((e) => {
    if (!e.near || !g.hasNode(e.source) || !g.hasNode(e.target)) return;
    g.mergeEdge(e.source, e.target, { weight: e.near });
  });
  const communities = g.order > 0 && g.size > 0
    ? louvain(g, { getEdgeWeight: 'weight', rng: mulberry32(42) })
    : {};

  // Degré pondéré : nomme le groupe d'après sa personne la plus reliée.
  const strength = {};
  apiEdges.forEach((e) => {
    strength[e.source] = (strength[e.source] ?? 0) + e.near;
    strength[e.target] = (strength[e.target] ?? 0) + e.near;
  });

  const members = {};
  Object.entries(communities).forEach(([id, c]) => { (members[c] ??= []).push(id); });
  const nameOf = Object.fromEntries(apiNodes.map((n) => [n.id, n.name]));
  const ordered = Object.entries(members)
    .filter(([, ids]) => ids.length >= 2)
    .sort((a, b) => b[1].length - a[1].length);
  const groupColor = {};
  const groupLabel = {};
  groups.value = ordered.map(([c, ids], i) => {
    const color = PALETTE[i] ?? NEUTRAL;
    const lead = ids.reduce((best, id) => ((strength[id] ?? 0) > (strength[best] ?? 0) ? id : best), ids[0]);
    groupColor[c] = color;
    groupLabel[c] = t('Autour de :name', { name: shortName(nameOf[lead]) });
    return { id: c, color, lead, label: groupLabel[c] };
  });

  // Autres cercles d'amis : une couleur par cercle.
  const otherCircles = [...new Map(apiNodes.filter((n) => n.outside && n.circle).map((n) => [n.circle.id, n.circle])).values()];
  const circleStyle = Object.fromEntries(otherCircles.map((c, i) => [c.id, { color: OTHER_PALETTE[i % OTHER_PALETTE.length] }]));
  otherCircleLegend.value = otherCircles.map((c) => ({ id: c.id, label: c.name, color: circleStyle[c.id].color }));

  const { placed, links } = photoLayout(center, apiNodes.map((n) => n.id), apiEdges);
  keptLinks.value = links;
  const nearCenter = {};
  apiEdges.forEach((e) => {
    if (e.source === center) nearCenter[e.target] = e.near;
    if (e.target === center) nearCenter[e.source] = e.near;
  });
  const nearest = Math.max(1, ...Object.values(nearCenter));
  nodes.value = apiNodes.map((n, idx) => {
    const c = communities[n.id];
    const other = n.outside && n.circle ? circleStyle[n.circle.id] : null;
    return {
      ...n,
      ...placed[n.id],
      idx,
      group: c ?? null,
      color: n.id === center ? 'var(--color-brand-500)' : (other?.color ?? groupColor[c] ?? NEUTRAL),
      groupLabel: n.id === center ? t('Au centre du réseau') : (n.outside ? (n.circle?.name ?? t('Autre cercle')) : (groupLabel[c] ?? t('Hors groupe'))),
      r: n.id === center ? 42 : Math.round(23 + 14 * Math.sqrt((nearCenter[n.id] ?? 0) / nearest)),
    };
  }).sort((a, b) => a.rank - b.rank);
  byId = Object.fromEntries(nodes.value.map((n) => [n.id, n]));
}

// ---------------------------------------------------------------------------
// Filtres (frise, liens album) + mise en évidence de la sélection
// ---------------------------------------------------------------------------

const inYear = (year) => yearLimit.value === null || (year !== null && year <= yearLimit.value);

const visibleEdges = computed(() => (nodes.value.length ? rawEdges.value : []) // dépend des positions
  .filter((e) => inYear(e.first_year))
  .map((e) => ({
    ...e,
    key: `${e.source}|${e.target}`,
    s: byId[e.source],
    t: byId[e.target],
    width: Math.min(8, 1 + Math.sqrt(e.near)),
  }))
  .filter((e) => e.s && e.t));

const presentNodes = computed(() => {
  if (yearLimit.value === null) return nodes.value;
  const ids = new Set([centerId.value]);
  visibleEdges.value.forEach((e) => { ids.add(e.source); ids.add(e.target); });
  return nodes.value.filter((n) => ids.has(n.id));
});

// Ce qui se dévoile : les plus proches du centre toujours, puis, là où l'on
// regarde, les plus proches d'abord. S'approcher ou se déplacer en montre
// d'autres ; le reste attend sous forme de points.
const FACES = 70;
const box = ref({ width: 0, height: 0 });
const visibleNodes = computed(() => {
  const { x, y, k } = transform.value;
  const margin = 40;
  let left = FACES;
  return presentNodes.value.filter((n) => {
    if (n.rank < NEAREST || n.id === selectedId.value || strongLinks.value.has(n.id)) return true;
    // Trop loin pour reconnaître un visage : on reste sur les proches.
    if (k < 0.42) return false;
    const sx = n.x * k + x;
    const sy = n.y * k + y;
    if (sx < -margin || sy < -margin || sx > box.value.width + margin || sy > box.value.height + margin) return false;
    return left-- > 0;
  });
});
const distantNodes = computed(() => {
  const shown = new Set(visibleNodes.value.map((n) => n.id));
  return presentNodes.value.filter((n) => !shown.has(n.id));
});

// Personne choisie : ses liens les plus forts seulement.
const strongLinks = computed(() => {
  const id = selectedId.value;
  if (!id) return new Map();
  return new Map(visibleEdges.value.filter(touches).sort((a, b) => b.near - a.near).slice(0, 14).map((e) => [e.source === id ? e.target : e.source, e]));
});
const drawnEdges = computed(() => {
  const shown = new Set(visibleNodes.value.map((n) => n.id));
  const key = new Set(keptLinks.value.map((e) => `${e.source}|${e.target}`));
  const chosen = new Set([...strongLinks.value.values()].map((e) => e.key));
  return visibleEdges.value.filter((e) => chosen.has(e.key) || (key.has(e.key) && shown.has(e.source) && shown.has(e.target)));
});

const neighbors = computed(() => Object.fromEntries(strongLinks.value));

const selected = computed(() => (nodes.value.length && selectedId.value ? byId[selectedId.value] ?? null : null));

function touches(e) {
  return e.source === selectedId.value || e.target === selectedId.value;
}

function edgeStroke(e) {
  if (selectedId.value && touches(e)) return selected.value.color;
  return 'currentColor';
}

function edgeOpacity(e) {
  // Liens ténus très discrets : la structure ressort sans pelote.
  const base = 0.16 + 0.6 * Math.min(1, e.near / 9);
  if (!selectedId.value) return base;
  return touches(e) ? 1 : base * 0.3;
}

function nodeOpacity(n) {
  if (!selectedId.value || n.id === selectedId.value || neighbors.value[n.id]) return 1;
  return 0.25;
}

// Les prénoms gardent la même taille à l'écran quand on s'éloigne.
const labelSize = computed(() => Math.min(30, Math.max(12, 12.5 / transform.value.k)));

function showLabel(n) {
  if (n.id === selectedId.value || neighbors.value[n.id] || n.is_self) return true;
  if (selectedId.value) return false;
  return transform.value.k >= 0.42 || n.rank < 12;
}

const totalPhotos = ref(0);
const hasOutside = computed(() => nodes.value.some((n) => n.outside));

// Frise : ~6 jalons répartis sur les années où des liens apparaissent.
const yearSteps = computed(() => {
  const years = [...new Set(rawEdges.value.map((e) => e.first_year).filter((y) => y !== null))].sort((a, b) => a - b);
  if (years.length < 2) return [];
  const picks = new Set();
  const n = Math.min(5, years.length);
  for (let i = 0; i < n; i++) picks.add(years[Math.round((i * (years.length - 1)) / Math.max(1, n))]);
  return [...picks].sort((a, b) => a - b).map((y) => ({ value: y, label: String(y) }))
    .concat([{ value: null, label: t("Aujourd'hui") }]);
});

const topLinks = computed(() => {
  const id = selectedId.value;
  if (!id) return [];
  const people = Object.fromEntries(nodes.value.map((n) => [n.id, n]));
  return rawEdges.value
    .filter((e) => e.kind === 'photo' && inYear(e.first_year) && (e.source === id || e.target === id))
    .map((e) => ({ other: e.source === id ? e.target : e.source, weight: e.weight }))
    // « Moi » est déjà résumé par la tuile « photos avec vous ».
    .filter((l) => people[l.other] && (l.other !== selfId.value || selected.value?.is_self))
    .sort((x, y) => y.weight - x.weight)
    .slice(0, 6)
    .map((l) => ({ color: NEUTRAL, ...people[l.other], ...byId[l.other], weight: l.weight }));
});

const withSelfWeight = computed(() => {
  if (!selected.value || !selfId.value || selected.value.is_self) return null;
  const e = rawEdges.value.find((x) => x.kind === 'photo'
    && ((x.source === selfId.value && x.target === selected.value.id) || (x.target === selfId.value && x.source === selected.value.id)));
  return e ? e.weight : null;
});

// Année de rencontre déclarée avec « moi » (réponse « comment vous êtes-vous connus »).
const metWithSelf = computed(() => {
  if (!selected.value || !selfId.value || selected.value.is_self) return null;
  const e = rawEdges.value.find((x) => x.met_year
    && ((x.source === selfId.value && x.target === selected.value.id) || (x.target === selfId.value && x.source === selected.value.id)));
  return e ? e.met_year : null;
});

// Photos ensemble : avec « moi » si la fiche existe, sinon rien.
const togetherFor = computed(() => (withSelfWeight.value ? 'vous' : null));

watch(selectedId, async (id) => {
  together.value = [];
  if (!id || !togetherFor.value) return;
  togetherLoading.value = true;
  try {
    const { data } = await axios.get('/network/together', { params: { a: selfId.value, b: id } });
    if (selectedId.value === id) together.value = data.slice(0, 9);
  } finally {
    togetherLoading.value = false;
  }
});

// ---------------------------------------------------------------------------
// Sélection, recherche, zoom
// ---------------------------------------------------------------------------

function select(id, center = false) {
  selectedId.value = id;
  if (center) centerOn(id);
}

function onBackgroundClick(event) {
  if (event.target === svgRef.value) selectedId.value = null;
}

const searchResults = computed(() => {
  if (!searchQuery.value.trim()) return [];
  return searchPeople(searchQuery.value, nodes.value).slice(0, 8);
});

function pickFromSearch(id) {
  searchQuery.value = '';
  yearLimit.value = null;
  select(id, true);
}

function setupZoom() {
  if (!svgRef.value) return;
  zoomBehavior = d3zoom()
    .scaleExtent([0.15, 4])
    .on('zoom', (event) => { transform.value = event.transform; });
  d3select(svgRef.value).call(zoomBehavior).on('dblclick.zoom', null);
}

function fitView(animate, list = nodes.value) {
  if (!svgRef.value || !zoomBehavior || !nodes.value.length) return;
  const { width, height } = svgRef.value.getBoundingClientRect();
  box.value = { width, height };
  const xs = list.map((n) => n.x);
  const ys = list.map((n) => n.y);
  const pad = 80;
  const minX = Math.min(...xs) - pad, maxX = Math.max(...xs) + pad;
  const minY = Math.min(...ys) - pad, maxY = Math.max(...ys) + pad;
  // Réserve l'en-tête (haut) et la frise (bas).
  const usableH = Math.max(100, height - 170);
  const k = Math.min(2, width / (maxX - minX), usableH / (maxY - minY));
  const t = zoomIdentity
    .translate(width / 2, 90 + usableH / 2)
    .scale(k)
    .translate(-(minX + maxX) / 2, -(minY + maxY) / 2);
  apply(t, animate);
}

// Téléphone : on part de soi, à une taille lisible — le réseau entier y fait
// des points de quelques pixels. « Tout afficher » reste à portée.
function startView(animate = false) {
  fitView(animate, nodes.value.slice(0, NEAREST));
  const me = byId[centerId.value];
  if (!me || !svgRef.value || !window.matchMedia('(max-width: 639px)').matches) return;
  const { width, height } = svgRef.value.getBoundingClientRect();
  if (transform.value.k < 0.7) apply(zoomIdentity.translate(width / 2, height / 2).scale(0.7).translate(-me.x, -me.y), animate);
}

function centerOn(id) {
  const n = byId[id];
  if (!n || !svgRef.value) return;
  const { width, height } = svgRef.value.getBoundingClientRect();
  const k = Math.max(transform.value.k, 1.2);
  apply(zoomIdentity.translate(width / 2, height / 2).scale(k).translate(-n.x, -n.y), true);
}

function zoomBy(factor) {
  if (!zoomBehavior) return;
  d3select(svgRef.value).transition().duration(250).call(zoomBehavior.scaleBy, factor);
}

function apply(t, animate) {
  const sel = d3select(svgRef.value);
  (animate ? sel.transition().duration(450) : sel).call(zoomBehavior.transform, t);
}

// ---------------------------------------------------------------------------

function shortName(name) {
  return (name || '').split(' ')[0];
}

function initials(name) {
  return (name || '?').split(/\s+/).filter(Boolean).slice(0, 2).map((p) => p[0].toUpperCase()).join('');
}
</script>

<style scoped>
/* Les visages glissent vers leur nouvelle place quand on en dévoile d'autres. */
.net-node { transition: transform .45s ease, opacity .2s; }
@media (prefers-reduced-motion: reduce) { .net-node { transition: none; } }
</style>
