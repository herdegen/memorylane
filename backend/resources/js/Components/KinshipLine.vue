<template>
  <!-- Le fil : par qui cette personne est de ma famille. Un point par
       personne ; monter = ses parents, descendre = ses enfants, à plat =
       conjoint. Toucher le trait lance la marche dans l'arbre. -->
  <div v-if="line" class="max-w-full">
    <Link
      :href="`/family-tree?kinship=${line.steps[line.steps.length - 1].id}`"
      class="block max-w-full overflow-x-auto [scrollbar-width:none] rounded focus-visible:outline-2 focus-visible:outline-brand-500"
      :aria-label="$t('Lien de parenté : :path. Voir dans l’arbre', { path: line.steps.map((s) => s.name).join(', ') })"
      :title="$t('Voir notre lien de parenté dans l\'arbre')"
    >
      <svg :viewBox="`0 0 ${drawing.width} ${drawing.height}`" :style="{ width: `${drawing.width}px`, maxWidth: all ? 'none' : '100%' }" class="block h-auto" aria-hidden="true">
        <path
          v-for="s in drawing.strokes" :key="s.d" :d="s.d"
          fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"
          :stroke-dasharray="s.dotted ? '0.5 8' : undefined"
          class="text-surface-800"
        />
        <g v-for="(n, i) in drawing.nodes" :key="i">
          <circle :cx="n.x" :cy="n.y" :r="n.last ? 7.5 : 5.5" stroke-width="2" :class="n.last ? 'fill-brand-600 stroke-brand-600' : 'fill-page stroke-surface-800'" />
          <text :x="n.tx" :y="n.ty" :text-anchor="n.anchor" class="font-hand text-[19px]" :class="n.last ? 'fill-brand-700' : 'fill-surface-900'">{{ n.name }}</text>
        </g>
      </svg>
    </Link>
    <button v-if="short || all" type="button" class="min-h-10 text-sm font-semibold text-surface-600 hover:text-surface-900 underline underline-offset-4" @click="all = !all">
      {{ all ? $t('Abréger') : $t('Voir toutes les générations') }}
    </button>
  </div>
</template>

<script setup>
import { computed, ref, watch } from 'vue';
import { Link } from '@inertiajs/vue3';

const props = defineProps({
  // { steps: [{ id, name }], edges: ['parent' | 'child' | 'spouse', …] } ou null.
  line: { type: Object, default: null },
});

const all = ref(false);
watch(() => props.line, () => { all.value = false; });

const MAX = 5;
const LEVEL = { parent: 1, child: -1, spouse: 0 };

const levels = computed(() => {
  const list = [0];
  for (const e of props.line?.edges ?? []) list.push(list[list.length - 1] + (LEVEL[e] ?? 0));
  return list;
});

// Long chemin : moi, mon parent, l'ancêtre commun, l'avant-dernier, la personne.
const kept = computed(() => {
  const n = props.line?.steps.length ?? 0;
  const every = [...Array(n).keys()];
  if (n <= MAX || all.value) return every;
  const top = levels.value.indexOf(Math.max(...levels.value));
  return [...new Set([0, 1, top, n - 2, n - 1])].sort((a, b) => a - b);
});
const short = computed(() => kept.value.length < (props.line?.steps.length ?? 0));

const drawing = computed(() => {
  const idx = kept.value;
  const last = idx.length - 1;
  const names = idx.map((i) => props.line.steps[i].name);
  const textWidth = (s) => s.length * 10.5 + 10;
  // Hauteur dessinée : un tronçon abrégé compte pour une seule marche.
  const h = [0];
  for (let k = 1; k <= last; k++) h.push(h[k - 1] + Math.sign(levels.value[idx[k]] - levels.value[idx[k - 1]]));
  const top = Math.max(...h);
  const step = top - Math.min(...h) > 4 ? 26 : 34;
  const y = h.map((v) => 34 + (top - v) * step);
  const x = [12];
  for (let k = 1; k <= last; k++) x.push(x[k - 1] + Math.max(84, (textWidth(names[k - 1]) + textWidth(names[k])) / 2));
  const width = x[last] + Math.max(16, textWidth(names[last]) / 2 + 4);

  const nodes = idx.map((_, k) => {
    const rises = k > 0 && h[k] > h[k - 1];
    const falls = k > 0 && h[k] < h[k - 1];
    const above = h[k] === top && top !== h[0] && k > 0;
    const place = k === 0 ? { tx: 4, ty: y[k] + 30, anchor: 'start' }
      : above ? { tx: x[k], ty: y[k] - 14, anchor: 'middle' }
        : k === last ? { tx: x[k], ty: y[k] + 32, anchor: 'middle' }
          : falls ? { tx: x[k] + 10, ty: y[k] - 5, anchor: 'start' }
            : rises ? { tx: x[k] + 4, ty: y[k] + 28, anchor: 'start' }
              : { tx: x[k], ty: y[k] + 30, anchor: 'middle' };
    return { x: x[k], y: y[k], name: names[k], last: k === last, ...place };
  });
  const strokes = nodes.slice(1).map((b, k) => {
    const a = nodes[k];
    const m = (a.x + b.x) / 2;
    return { d: `M${a.x} ${a.y}C${m + 6} ${a.y - 2} ${m - 6} ${b.y + 2} ${b.x} ${b.y}`, dotted: idx[k + 1] - idx[k] > 1 };
  });
  return { nodes, strokes, width: Math.ceil(width), height: Math.max(...y) + 42 };
});
</script>
