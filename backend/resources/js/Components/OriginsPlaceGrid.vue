<template>
  <div>
    <div class="mt-1 flex items-center gap-2">
      <p class="min-w-0 flex-1 truncate font-semibold text-surface-800" :class="large ? 'text-lg' : 'text-sm'">
        📍 {{ place }} · {{ $tc(':count ancêtre|:count ancêtres', grid.count) }}
      </p>
      <button type="button" class="shrink-0 font-semibold text-brand-700 dark:text-brand-300 hover:underline" :class="large ? 'text-sm' : 'text-xs'" @click="emit('back')">{{ $t('Retour') }}</button>
    </div>
    <p class="mt-1 min-h-[1.25rem] text-surface-600" :class="large ? 'text-sm' : 'text-xs'">
      <template v-if="picked">
        <a :href="`/people/${picked.id}`" class="font-semibold text-surface-900 hover:underline">{{ picked.name }}</a>
        <span v-if="years(picked)" class="text-surface-500"> ({{ years(picked) }})</span>
        <template v-if="picked.id !== meId">
          · <button type="button" class="text-brand-700 dark:text-brand-300 underline" @click="emit('branch', picked.id)">{{ $t('Voir sa branche') }}</button>
        </template>
      </template>
      <template v-else>{{ $t('Une colonne par nom de famille, une rangée par génération. Touche un point pour voir qui c’est et ses liens avec les autres familles.') }}</template>
    </p>
    <div :class="scrollClass" :style="maxHeight ? { maxHeight } : null" class="mt-1 overflow-auto rounded-xl border border-surface-100" @scroll="emit('scrolled')">
      <svg :width="grid.width * scale" :height="grid.height * scale" :viewBox="`0 0 ${grid.width} ${grid.height}`" class="block text-surface-700" role="img" :aria-label="place">
        <!-- Années des générations, à gauche -->
        <text v-for="r in grid.rows" :key="`r${r.gen}`" :x="8" :y="r.y + 4" font-size="12" fill="currentColor" opacity=".55">{{ r.label }}</text>
        <!-- Noms de famille, en tête de colonne -->
        <g v-for="c in grid.cols" :key="`c${c.key}`">
          <circle :cx="c.x - 2" :cy="16" r="5" :fill="c.color" />
          <text :x="c.x + 7" :y="20.5" font-size="12.5" font-weight="700" fill="currentColor">{{ c.label }}</text>
        </g>
        <!-- Même nom : le fil de la lignée, toujours. Vers une autre
             famille (par une mère) : en pointillé léger pour un lieu
             modeste, sinon seulement autour du point touché. -->
        <path
          v-for="(l, i) in grid.links.filter((l) => l.same || grid.showCross || (pickedId && (l.c === pickedId || l.a === pickedId)))"
          :key="`l${i}`"
          :d="l.d"
          fill="none"
          :stroke="l.color"
          :stroke-dasharray="l.same || (pickedId && (l.c === pickedId || l.a === pickedId)) ? null : '3 3'"
          :stroke-width="pickedId && (l.c === pickedId || l.a === pickedId) ? 3.2 : (l.same ? 2.6 : 1.6)"
          :opacity="pickedId ? (l.c === pickedId || l.a === pickedId ? 0.95 : 0.2) : (l.same ? 0.75 : 0.45)"
        />
        <g v-for="d in grid.dots" :key="d.p.id" style="cursor:pointer" @click="emit('pick', d.p.id)">
          <title>{{ d.p.name }}{{ years(d.p) ? ` (${years(d.p)})` : '' }}</title>
          <circle :data-dot="d.p.id" :cx="d.x" :cy="d.y" :r="pickedId === d.p.id ? 11 : 9" :fill="colorOf(d.p)" :stroke="pickedId === d.p.id ? '#111827' : '#fff'" stroke-width="2" />
          <text :x="d.x + 14" :y="d.y + 1" font-size="12" font-weight="600" fill="currentColor" opacity=".9">{{ shortFirst(d.p) }}</text>
          <text v-if="d.p.birth_year" :x="d.x + 14" :y="d.y + 14" font-size="11" fill="currentColor" opacity=".6">{{ d.p.birth_year }}</text>
        </g>
        <!-- Parent né ailleurs : une amorce qui sort (père à gauche,
             mère à droite), avec le lieu ; sa branche continue là-bas. -->
        <g v-for="o in (showOuts ? grid.outs : [])" :key="o.key" opacity=".7">
          <title>{{ o.title }}</title>
          <path :d="o.d" fill="none" :stroke="o.color" stroke-width="1.5" stroke-dasharray="2 2" />
          <path :d="o.head" :fill="o.color" />
          <text :x="o.tx" :y="o.ty" :text-anchor="o.father ? 'end' : 'start'" font-size="10.5" fill="currentColor">{{ o.place }}</text>
        </g>
      </svg>
    </div>
  </div>
</template>

<script setup>
// Grille d'un lieu (« Mes origines ») : une colonne par nom de famille, une
// rangée par génération. Affichée dans le panneau (téléphone) ou posée sur
// la ville (ordinateur, avec les fils qui partent des points : data-dot).
defineProps({
  grid: { type: Object, required: true },
  place: { type: String, default: '' },
  picked: { type: Object, default: null },
  pickedId: { type: String, default: null },
  meId: { type: String, default: null },
  colorOf: { type: Function, required: true },
  years: { type: Function, required: true },
  shortFirst: { type: Function, required: true },
  // Amorces des parents nés ailleurs dans la grille (sinon : vrais fils sur la carte).
  showOuts: { type: Boolean, default: true },
  scrollClass: { type: String, default: 'max-h-[46vh] sm:max-h-[68vh]' },
  // Grille posée sur la ville : agrandie pour occuper la place disponible.
  scale: { type: Number, default: 1 },
  maxHeight: { type: String, default: null },
  large: { type: Boolean, default: false },
});
const emit = defineEmits(['pick', 'branch', 'back', 'scrolled']);
</script>
