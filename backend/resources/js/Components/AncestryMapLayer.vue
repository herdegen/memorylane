<template>
  <!-- Par-dessus la carte : seuls les contrôles captent le pointeur. -->
  <div class="pointer-events-none absolute inset-0 z-[1000]">
    <div class="absolute inset-x-0 bottom-3 md:bottom-5 flex justify-center px-3">
      <div
        ref="card"
        class="pointer-events-auto w-full max-w-xl rounded-2xl border border-surface-200 bg-white/95 p-3 shadow-warm-lg backdrop-blur dark:bg-surface-50/95"
        @keydown.esc="emit('close')"
      >
        <div class="flex items-center justify-between gap-2">
          <p class="font-semibold text-surface-900">🌳 {{ $t('Mes origines') }}<span v-if="growingYear" class="ml-2 font-display text-brand-700 dark:text-brand-300 tabular-nums">{{ growingYear }}</span></p>
          <button type="button" class="text-surface-400 hover:text-surface-700 p-1" :aria-label="$t('Revenir à la carte')" @click="emit('close')">✕</button>
        </div>

        <p v-if="state === 'loading'" class="mt-1 text-sm text-surface-600">{{ $t('On remonte l’arbre…') }}</p>

        <template v-else-if="state === 'empty'">
          <p class="mt-1 text-sm text-surface-600">
            {{ $t('Pas encore de lieu de naissance connu pour toi ou tes ancêtres : complète les lieux de naissance dans l’arbre.') }}
          </p>
          <p v-if="pending" class="mt-1 text-xs text-surface-500">{{ pendingLabel }}</p>
        </template>

        <template v-else-if="state === 'ready'">
          <!-- Côté : tout, ou seulement les ancêtres de mon père / de ma mère -->
          <div class="mt-2 inline-flex rounded-full border border-surface-200 p-0.5 text-sm" role="radiogroup" :aria-label="$t('Côté')">
            <button
              v-for="opt in sideOptions"
              :key="opt.value ?? 'all'"
              type="button"
              role="radio"
              :aria-checked="side === opt.value"
              :disabled="opt.disabled"
              class="rounded-full px-3 py-1 transition-colors disabled:opacity-40"
              :class="side === opt.value ? 'bg-brand-600 text-white' : 'text-surface-700 hover:bg-surface-100'"
              @click="side = opt.value"
            >{{ opt.label }}</button>
          </div>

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
          <div class="mt-2 flex flex-wrap gap-1.5 max-h-24 overflow-y-auto">
            <button
              v-for="s in legend"
              :key="s.key"
              type="button"
              class="inline-flex items-center gap-1.5 rounded-full border px-2 py-0.5 text-xs transition-opacity"
              :class="[surnameFilter && surnameFilter !== s.key ? 'opacity-40' : '', surnameFilter === s.key ? 'border-surface-500' : 'border-surface-200']"
              :title="$t('Ne montrer que la lignée :name', { name: s.label })"
              @click="surnameFilter = surnameFilter === s.key ? null : s.key"
            >
              <span class="h-2.5 w-2.5 rounded-full" :style="{ backgroundColor: s.color }" aria-hidden="true"></span>
              {{ s.label }} <span class="text-surface-400">{{ s.count }}</span>
            </button>
          </div>

          <p v-if="missingCount || pending" class="mt-2 text-xs text-surface-500">
            <template v-if="missingCount">{{ tc(':count ancêtre sans lieu de naissance connu (pas sur la carte).|:count ancêtres sans lieu de naissance connu (pas sur la carte).', missingCount) }}</template>
            <template v-if="pending">{{ missingCount ? ' ' : '' }}{{ pendingLabel }}</template>
          </p>
        </template>
      </div>
    </div>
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

const props = defineProps({
  map: { type: Object, required: true },
  initialBranch: { type: String, default: null },
  initialSide: { type: String, default: null }, // 'pere' | 'mere' | null
});
const emit = defineEmits(['close', 'update:branch', 'update:side']);
const toast = useToast();
const { isDark } = useTheme();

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
// pays) forment une petite grappe autour du lieu, en tournesol, au lieu de
// s'empiler ; écarts en pixels, recalculés au zoom.
let offsets = new Map();
let clustered = new Set();
let spreads = [];          // grappes ouvertes : { center, points } pour les « pattes »
let hoveredPlace = null;   // lieu survolé : sa grappe s'écarte franchement
const CLUSTER_MIN = 4;   // à partir de 4 naissances au même lieu : un badge
const SPREAD_ZOOM = 11;  // zoom « ville » : le badge s'ouvre en grappe
const placeKey = (p) => `${p.latitude},${p.longitude}`;
function computeOffsets(list) {
  offsets = new Map();
  clustered = new Set();
  spreads = [];
  const groups = new Map();
  for (const p of list.filter(placed)) {
    const k = placeKey(p);
    if (!groups.has(k)) groups.set(k, []);
    groups.get(k).push(p);
  }
  const zoom = props.map.getZoom();
  const open = zoom >= SPREAD_ZOOM;
  // Plus on se rapproche, plus la grappe se desserre.
  const zoomFactor = Math.max(1, 1 + (zoom - 8) * 0.45);
  for (const [k, g] of groups) {
    if (g.length < 2) continue;
    const hovered = k === hoveredPlace;
    // Lieu très peuplé, vu de loin : un seul badge (pas de grappe ni de
    // fils internes) ; il s'ouvre en zoomant au niveau de la ville, ou au survol.
    if (g.length >= CLUSTER_MIN && !open && !hovered) {
      g.forEach((p) => clustered.add(p.id));
      continue;
    }
    g.sort((a, b) => a.generation - b.generation || (a.birth_year ?? 0) - (b.birth_year ?? 0));
    const center = props.map.latLngToContainerPoint([g[0].latitude, g[0].longitude]);
    const step = (hovered ? 26 : 12) * zoomFactor;
    const points = [];
    g.forEach((p, i) => {
      const r = step * Math.sqrt(i + 0.6);
      const a = i * 2.39996; // angle d'or
      const ll = props.map.containerPointToLatLng(L.point(center.x + r * Math.cos(a), center.y + r * Math.sin(a)));
      offsets.set(p.id, ll);
      points.push(ll);
    });
    if (hovered || open) spreads.push({ key: k, center: L.latLng(g[0].latitude, g[0].longitude), points });
  }
}

// Survol d'une grappe ou d'un badge : elle s'écarte ; elle se referme un
// moment après qu'on l'a quittée (le temps d'atteindre un point écarté).
let unhoverTimer = null;
function hoverPlace(key) {
  clearTimeout(unhoverTimer);
  if (hoveredPlace === key) return;
  hoveredPlace = key;
  draw({ refit: false });
  // Sans survol d'un des points écartés dans la foulée : elle se referme.
  unhoverTimer = setTimeout(() => { if (hoveredPlace === key) { hoveredPlace = null; draw({ refit: false }); } }, 1600);
}
function leavePlace() {
  clearTimeout(unhoverTimer);
  unhoverTimer = setTimeout(() => { if (hoveredPlace) { hoveredPlace = null; draw({ refit: false }); } }, 900);
}
const pos = (p) => offsets.get(p.id) || L.latLng(p.latitude, p.longitude);

function focusOn(p) {
  if (placed(p)) props.map.flyTo(pos(p), Math.max(props.map.getZoom(), 9), { duration: 0.8 });
  else toast.info(t('Lieu de naissance inconnu pour :name.', { name: p.name }));
}

// Fiches montrées : tout, une branche, ou une lignée (un nom de famille, et moi).
const shown = computed(() => {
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
async function draw({ refit = true, animate = refit } = {}) {
  const seq = ++drawSeq;
  // Le panneau doit être affiché pour qu'on sache quelle place il prend.
  await nextTick();
  if (!alive || seq !== drawSeq) return;
  if (layer) layer.remove();
  layer = L.layerGroup().addTo(props.map);
  const set = shown.value;
  const list = people.value.filter((p) => set.has(p.id));
  if (refit) {
    const pts0 = list.filter(placed).map((p) => [p.latitude, p.longitude]);
    props.map.invalidateSize();
    const below0 = (card.value?.offsetHeight || 0) + 24;
    // Recadrage : le zoom qu'il déclenche ne doit pas relancer un dessin
    // (il effacerait celui-ci et son animation).
    fitting = true;
    if (pts0.length) props.map.fitBounds(L.latLngBounds(pts0), { maxZoom: 10, paddingTopLeft: [24, 72], paddingBottomRight: [24, below0], animate: false });
    fitting = false;
  }
  computeOffsets(list);

  // Fils : de chaque enfant situé vers ses premiers ancêtres situés, à la
  // couleur de leur nom ; en arc (comme des racines), plus fins et plus
  // pâles en remontant les générations.
  const lines = [];
  for (const child of list.filter(placed)) {
    for (const pid of [child.father_id, child.mother_id].filter(Boolean)) {
      for (const parent of placedAbove(pid, set)) {
        if (pos(parent).equals(pos(child))) continue;
        const g = parent.generation;
        const line = L.polyline(arc(pos(child), pos(parent), pid === child.father_id ? 1 : -1), {
          color: colorOf(parent),
          weight: Math.max(1.3, 4.6 - g * 0.32),
          opacity: Math.max(0.4, 0.92 - g * 0.04),
          dashArray: pid === parent.id ? null : '5 7',
          lineCap: 'round',
        })
          .bindTooltip(escapeHtml(parent.name), { sticky: true })
          .on('click', () => { branch.value = parent.id; })
          .addTo(layer);
        lines.push({ line, g, dashed: pid !== parent.id });
      }
    }
  }
  if (animate) grow(lines, list);

  // « Pattes » : chaque point écarté reste relié à son vrai lieu.
  for (const sp of spreads) {
    for (const ll of sp.points) {
      L.polyline([sp.center, ll], { color: '#64748b', weight: 1, opacity: 0.55, interactive: false }).addTo(layer);
    }
    L.circleMarker(sp.center, { radius: 2.5, color: '#475569', weight: 1, fillColor: '#475569', fillOpacity: 1, interactive: false }).addTo(layer);
  }

  // Points : un par lieu, avec toutes les naissances de ce lieu.
  const places = new Map();
  for (const p of list.filter(placed)) {
    // Chacun son point (écarté s'il partage son lieu), sauf un lieu
    // regroupé en badge.
    const k = clustered.has(p.id) ? `${p.latitude},${p.longitude}` : p.id;
    if (!places.has(k)) places.set(k, []);
    places.get(k).push(p);
  }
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
            html: `<div style="display:flex;align-items:center;gap:4px;padding:2px 8px 2px 3px;border-radius:999px;background:#fff;border:2px solid ${color};box-shadow:0 2px 6px rgba(0,0,0,.25);font:600 12px/1.2 system-ui,sans-serif;color:#1f2937;white-space:nowrap"><span style="display:inline-grid;place-items:center;min-width:20px;height:20px;border-radius:999px;background:${color};color:#fff;font-size:11px">${group.length}</span>${escapeHtml(shortPlace(first.birth_place))}</div>`,
            iconSize: null,
            iconAnchor: [14, 14],
          }),
          riseOnHover: true,
        }).addTo(layer)
      : L.circleMarker(pos(first), {
      className: `ml-origins-g${Math.min(first.generation, 30)}`,
      // Plus on remonte, plus le point est petit.
      radius: isMe ? 10 : Math.max(4, 8 - first.generation * 0.4),
      color: '#ffffff', weight: 2, fillColor: colorOf(first), fillOpacity: 0.95,
    }).addTo(layer);
    const zoomBtn = isCluster ? `<button type="button" data-zoom="1" style="margin-top:6px;font-size:12px;font-weight:600;color:#b45309;text-decoration:underline">${escapeHtml(t('Zoomer pour voir chacun'))}</button>` : '';
    const label = escapeHtml(t('Voir sa branche'));
    const rows = group.map((p) => `<li style="margin:2px 0"><a href="/people/${p.id}" class="font-semibold">${escapeHtml(p.name)}</a>${years(p) ? ` <span style="opacity:.7">(${years(p)})</span>` : ''}${p.id === meId.value ? '' : `<br><button type="button" data-branch="${p.id}" style="font-size:12px;color:#b45309;text-decoration:underline">${label}</button>`}</li>`).join('');
    marker.bindPopup(`<div style="min-width:190px"><div style="font-weight:600;margin-bottom:4px">${escapeHtml(first.birth_place)}${isCluster ? ` · ${escapeHtml(tc(':count ancêtre|:count ancêtres', group.length))}` : ''}</div><ul style="margin:0;padding-left:16px;max-height:220px;overflow-y:auto">${rows}</ul>${zoomBtn}</div>`);
    marker.on('popupopen', (e) => {
      e.popup.getElement()?.querySelector('[data-zoom]')?.addEventListener('click', () => {
        props.map.closePopup();
        props.map.flyTo([first.latitude, first.longitude], SPREAD_ZOOM + 1, { duration: 0.8 });
      });
      e.popup.getElement()?.querySelectorAll('[data-branch]').forEach((btn) => {
        btn.addEventListener('click', () => { branch.value = btn.dataset.branch; props.map.closePopup(); });
      });
    });
    // Survol : sa grappe (ou son badge) s'écarte.
    const shared = list.some((o) => o.id !== first.id && placed(o) && placeKey(o) === placeKey(first));
    if (shared || isCluster) {
      marker.on('mouseover', () => hoverPlace(placeKey(first)));
      marker.on('mouseout', leavePlace);
    }
    marker.bindTooltip(escapeHtml(isCluster ? `${shortPlace(first.birth_place)} : ${tc(':count ancêtre|:count ancêtres', group.length)}` : first.name), { direction: 'top', offset: [0, -6] });
  }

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
  emit('update:branch', branch.value);
  if (state.value === 'ready') draw();
});
watch(surnameFilter, (v) => { if (v) branch.value = null; });

onMounted(async () => {
  props.map.on('zoomend', onZoom);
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
  } catch (e) {
    toast.error(apiError(e, t('Impossible de charger tes origines.')));
    emit('close');
  }
});

onBeforeUnmount(() => {
  alive = false;
  clearTimeout(unhoverTimer);
  props.map.off('zoomend', onZoom);
  growTimers.forEach(clearTimeout);
  softenTiles(false);
  if (layer) layer.remove();
});
</script>
