<template>
  <!-- L'arbre au téléphone : pas de grande toile à faire glisser. Quelqu'un au
       centre, ses parents et grands-parents au-dessus, conjoint, enfants, frères
       et sœurs au-dessous ; toucher quelqu'un le met au centre. Tout tient dans
       la largeur, on ne fait défiler que de haut en bas. -->
  <div class="px-4 pt-2 pb-28 max-w-md mx-auto">
    <!-- Chercher / revenir à soi -->
    <div class="flex gap-2">
      <div class="relative flex-1 min-w-0">
        <svg class="absolute left-3 top-3 w-5 h-5 text-surface-400 pointer-events-none" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="6" /><path stroke-linecap="round" d="M20 20l-4.5-4.5" /></svg>
        <input
          v-model="query"
          type="search"
          autocomplete="off"
          class="form-input h-11 !pl-10 !border-0 !border-b !border-surface-400 !rounded-none !bg-transparent"
          :placeholder="$t('Chercher quelqu’un…')"
          :aria-label="$t('Chercher quelqu’un dans l’arbre')"
          @focus="loadPeople"
        />
        <div v-if="query.trim()" class="absolute z-30 inset-x-0 mt-1 max-h-[55dvh] overflow-y-auto rounded-xl border border-surface-200 bg-white shadow-warm-lg">
          <button
            v-for="p in results"
            :key="p.id"
            type="button"
            data-found class="w-full min-h-13 px-3 py-1.5 flex items-center gap-3 text-left border-b border-surface-100 last:border-0 active:bg-surface-50"
            @click="pickFound(p)"
          >
            <PersonAvatar :person="p" alt="" :size="9" class="shrink-0" fallback-class="bg-surface-200 text-surface-600 font-semibold" />
            <span class="min-w-0">
              <span class="block font-medium text-surface-900 truncate">{{ p.name }}</span>
              <span v-if="p.birth_date" class="block text-xs text-surface-500">{{ String(p.birth_date).slice(0, 4) }}</span>
            </span>
          </button>
          <p v-if="!results.length" class="px-4 py-4 text-sm text-surface-500">{{ people ? $t('Personne de ce nom dans l’arbre.') : $t('Chargement…') }}</p>
        </div>
      </div>
      <button v-if="canGoHome" type="button" class="shrink-0 h-11 px-4 rounded-chip border border-surface-400 font-semibold text-surface-900" @click="show(selfId)">
        {{ $t('Moi') }}
      </button>
    </div>

    <!-- Deux lectures : la famille proche, les ancêtres -->
    <div class="mt-1.5 grid grid-cols-2 border-b border-surface-300" role="tablist">
      <button
        v-for="v in views"
        :key="v.key"
        type="button"
        role="tab"
        :aria-selected="view === v.key"
        class="h-11 -mb-px border-b-2 text-[15px] font-semibold"
        :class="view === v.key ? 'border-brand-500 text-surface-900' : 'border-transparent text-surface-600'"
        @click="setView(v.key)"
      >{{ v.label }}</button>
    </div>

    <p v-if="error" class="mt-8 text-center text-surface-600">{{ error }} <button type="button" class="font-semibold text-brand-700 underline" @click="show(wanted)">{{ $t('Réessayer') }}</button></p>

    <!-- ===== La famille ===== -->
    <Transition v-else :name="motion" mode="out-in">
      <div v-if="view === 'family' && family" :key="family.focus.id" data-tour="tree" class="pt-2">
        <!-- Grands-parents, au-dessus de leur enfant -->
        <div v-if="hasGrandparents" class="grid grid-cols-2 gap-x-3">
          <div v-for="side in sides" :key="side.key" class="grid grid-cols-2">
            <template v-for="g in side.grandparents" :key="g.key">
              <TreePerson v-if="g.person" :person="g.person" small @pick="go($event, 'up')" />
              <span v-else class="self-center text-center text-xs text-surface-400" aria-hidden="true">?</span>
            </template>
            <span class="tree-couple col-span-2" :class="{ invisible: !side.known }" aria-hidden="true"></span>
          </div>
        </div>
        <!-- Parents -->
        <div class="grid grid-cols-2 gap-x-3">
          <template v-for="side in sides" :key="side.key">
            <TreePerson v-if="side.person" :person="side.person" @pick="go($event, 'up')" />
            <span v-else class="self-center py-6 text-center text-sm text-surface-400">{{ side.unknown }}</span>
          </template>
        </div>
        <span class="tree-couple" aria-hidden="true"></span>

        <!-- Au centre -->
        <section class="tree-focus rounded-card border border-surface-400 bg-white p-3" aria-live="polite">
          <Link :href="`/people/${family.focus.id}`" class="flex items-center gap-4">
            <PersonAvatar :person="family.focus" alt="" shape="rounded" eager class="w-20 h-24 shrink-0" fallback-class="bg-surface-100 text-surface-400 font-display text-4xl font-semibold" />
            <span class="min-w-0">
              <span v-if="family.focus.relation" class="block text-sm font-semibold text-brand-700 dark:text-brand-300">{{ family.focus.relation }}</span>
              <span class="block font-display text-[22px] leading-tight font-bold text-surface-900">{{ family.focus.name }}</span>
              <span v-if="family.focus.life" class="block mt-1 font-hand text-[17px] leading-none text-surface-700">{{ family.focus.life }}</span>
            </span>
          </Link>
          <Link :href="`/people/${family.focus.id}`" class="mt-3 h-11 rounded-chip bg-action text-white font-semibold flex items-center justify-center">
            {{ family.focus.photos ? $tc('Sa fiche et sa photo|Sa fiche et ses :count photos', family.focus.photos) : $t('Voir sa fiche') }}
          </Link>
          <!-- Conjoint(s) : à côté, dans la même carte -->
          <button
            v-for="s in family.spouses"
            :key="s.id"
            type="button"
            class="mt-3 w-full min-h-14 pt-3 border-t border-surface-200 flex items-center gap-3 text-left"
            @click="go(s, 'side')"
          >
            <PersonAvatar :person="s" alt="" shape="rounded" class="w-12 h-12 shrink-0" fallback-class="bg-surface-200 text-surface-600 font-semibold" />
            <span class="flex-1 min-w-0">
              <span class="block font-semibold text-surface-900 truncate">{{ s.name }}</span>
              <span class="block text-xs text-surface-600">{{ s.union }}</span>
            </span>
            <span class="text-surface-400" aria-hidden="true">›</span>
          </button>
        </section>

        <!-- Enfants, puis frères et sœurs -->
        <template v-for="group in groups" :key="group.key">
          <span v-if="group.key === 'children'" class="tree-join" aria-hidden="true"></span>
          <h2 class="font-display text-lg font-semibold text-surface-900" :class="group.key === 'children' ? 'text-center' : 'mt-6 pt-4 border-t border-surface-200'">{{ group.label }}</h2>
          <div class="mt-1 grid gap-x-2 gap-y-2" :class="group.people.length === 1 ? 'grid-cols-1 max-w-40 mx-auto' : group.people.length === 2 ? 'grid-cols-2' : 'grid-cols-3'">
            <TreePerson v-for="p in group.shown" :key="p.id" :person="p" @pick="go($event, group.key === 'children' ? 'down' : 'side')" />
          </div>
          <button v-if="group.people.length > group.shown.length" type="button" class="mt-2 w-full h-11 rounded-chip border border-surface-400 font-semibold text-surface-800" @click="opened[group.key] = true">
            {{ $tc('Voir :count autre|Voir les :count autres', group.people.length - group.shown.length) }}
          </button>
        </template>
      </div>

      <!-- ===== Les ancêtres ===== -->
      <div v-else-if="view === 'ancestors' && generations" :key="'a' + wanted" class="pt-4">
        <p v-if="!generations.length" class="py-10 text-center text-surface-600">{{ $t('Aucun parent connu pour :name.', { name: family?.focus.first_name }) }}</p>
        <section v-for="g in shownGenerations" :key="g.generation" class="mb-6">
          <h2 class="flex items-baseline justify-between gap-3 pb-1.5 border-b border-surface-300">
            <span class="font-display text-xl font-semibold text-surface-900">{{ generationLabel(g.generation) }}</span>
            <span class="text-xs text-surface-500">{{ g.people.length }}<template v-if="g.around"> · {{ $t('nés vers :year', { year: g.around }) }}</template></span>
          </h2>
          <div class="mt-2 grid grid-cols-2 gap-x-4">
            <div v-for="side in ['father', 'mother']" :key="side" class="min-w-0">
              <p class="text-xs text-surface-500 mb-1">{{ side === 'father' ? $t('Côté père') : $t('Côté mère') }}</p>
              <button
                v-for="p in g[side]"
                :key="p.id"
                type="button"
                class="w-full min-h-13 py-1 flex items-center gap-2 text-left active:bg-surface-100 rounded-lg"
                @click="go(p, 'up')"
              >
                <PersonAvatar :person="p" alt="" shape="rounded" class="w-10 h-10 shrink-0" fallback-class="bg-surface-200 text-surface-600 text-sm font-semibold" />
                <span class="min-w-0 leading-tight">
                  <span class="block text-sm font-semibold text-surface-900 line-clamp-2">{{ p.first_name }} {{ p.last_name }}</span>
                  <span v-if="p.life" class="block text-xs text-surface-500">{{ p.life }}</span>
                </span>
              </button>
              <p v-if="!g[side].length" class="py-3 text-xs text-surface-400">{{ $t('Inconnus') }}</p>
            </div>
          </div>
        </section>
        <button v-if="generations.length > shownGenerations.length" type="button" class="w-full h-12 rounded-chip border border-surface-400 font-semibold text-surface-900" @click="depth += 3">
          {{ $t('Remonter plus loin') }}
        </button>
      </div>

      <p v-else class="py-16 text-center text-surface-500">{{ $t('Chargement de l’arbre…') }}</p>
    </Transition>

    <p class="mt-8 pt-4 border-t border-surface-200 flex flex-wrap justify-center gap-x-6 text-sm font-semibold text-brand-700 dark:text-brand-300">
      <button type="button" class="min-h-11" @click="$emit('overview')">{{ $t('Voir l’arbre entier') }}</button>
      <Link href="/network" class="min-h-11 inline-flex items-center">{{ $t('Voir le réseau') }}</Link>
    </p>
  </div>
</template>

<script setup>
import { ref, reactive, computed, onMounted } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import axios from 'axios';
import PersonAvatar from '@/Components/PersonAvatar.vue';
import TreePerson from '@/Components/Tree/TreePerson.vue';
import { usePeopleDirectory } from '@/Composables/usePeopleDirectory';
import { searchPeople } from '@/utils/personSearch';
import { apiError } from '@/utils/apiError';
import { t, tc } from '@/i18n';

const emit = defineEmits(['overview', 'loaded']);

const selfId = usePage().props.auth?.user?.person_id || null;
const params = () => new URLSearchParams(window.location.search);

// ---- Qui est au centre ------------------------------------------------------
const family = ref(null);
const generations = ref(null);
const wanted = ref(params().get('personne'));
const view = ref(params().get('vue') === 'ancetres' ? 'ancestors' : 'family');
const motion = ref('tree-fade');
const error = ref('');
const opened = reactive({});
const canGoHome = computed(() => selfId && family.value && (family.value.focus.id !== selfId || view.value !== 'family'));
const views = computed(() => [{ key: 'family', label: t('La famille') }, { key: 'ancestors', label: t('Les ancêtres') }]);

let request = 0;
const load = async () => {
  const mine = ++request;
  error.value = '';
  try {
    const { data } = await axios.get(`/family-tree/famille${wanted.value ? `/${wanted.value}` : ''}`);
    if (mine !== request) return;
    const ancestors = view.value === 'ancestors' ? (await axios.get(`/family-tree/ancetres/${data.focus.id}`)).data.generations : null;
    if (mine !== request) return;
    Object.keys(opened).forEach((k) => delete opened[k]);
    depth.value = 4;
    family.value = data;
    generations.value = ancestors;
    wanted.value = data.focus.id;
    emit('loaded');
  } catch (e) {
    if (mine === request) error.value = apiError(e, t('Impossible d’afficher cette personne.'));
  }
};

// L'adresse suit : le bouton Retour du téléphone revient à la personne d'avant.
const visit = (id, v = 'family') => {
  const url = `/family-tree?personne=${id}${v === 'ancestors' ? '&vue=ancetres' : ''}`;
  router.push({ url, preserveState: true, preserveScroll: true });
};
const show = (id) => {
  wanted.value = id;
  view.value = 'family';
  if (id) visit(id);
  window.scrollTo({ top: 0 });
  return load();
};
const go = (person, direction) => {
  motion.value = { up: 'tree-up', down: 'tree-down' }[direction] || 'tree-fade';
  return show(person.id);
};
const setView = (v) => {
  if (view.value === v) return;
  motion.value = 'tree-fade';
  view.value = v;
  visit(wanted.value, v);
  if (v === 'ancestors') generations.value = null;
  load();
};
onMounted(async () => {
  await load();
  // L'annuaire de la recherche, prêt avant qu'on y touche.
  (window.requestIdleCallback || ((f) => setTimeout(f, 1500)))(() => loadPeople());
});

// ---- La famille -------------------------------------------------------------
const sides = computed(() => {
  const f = family.value;
  const [father, mother] = [f.parents.find((p) => p.gender !== 'F'), f.parents.find((p) => p.gender === 'F')];
  // Deux parents de même genre (ou non précisé) : l'ordre du serveur.
  const pair = f.parents.length === 2 && !(father && mother) ? f.parents : [father, mother];
  return pair.map((person, i) => {
    const g = (person && f.grandparents?.[person.id]) || {};
    return {
      key: i ? 'mother' : 'father',
      person,
      unknown: i ? t('Mère inconnue') : t('Père inconnu'),
      known: !!(g.father || g.mother),
      grandparents: [{ key: 'f', person: g.father }, { key: 'm', person: g.mother }].filter(() => g.father || g.mother),
    };
  });
});
const hasGrandparents = computed(() => sides.value.some((s) => s.known));

const FIRST = 6;
const siblingsLabel = (list) => {
  const women = list.filter((p) => p.gender === 'F').length;
  if (list.length === 1) return women ? t('Sa sœur') : t('Son frère');
  return women === list.length ? t('Ses sœurs') : women === 0 ? t('Ses frères') : t('Ses frères et sœurs');
};
const groups = computed(() => [
  { key: 'children', people: family.value.children, label: tc(':count enfant|:count enfants', family.value.children.length) },
  { key: 'siblings', people: family.value.siblings, label: siblingsLabel(family.value.siblings) },
].filter((g) => g.people.length).map((g) => ({
  ...g,
  // Jamais un bouton pour une seule personne de plus.
  shown: opened[g.key] || g.people.length <= FIRST + 1 ? g.people : g.people.slice(0, FIRST),
})));

// ---- Les ancêtres -------------------------------------------------------------
const depth = ref(4);
const generationLabel = (n) => [null, t('Parents'), t('Grands-parents'), t('Arrière-grands-parents')][n] || t(':n générations plus haut', { n });
const shownGenerations = computed(() => generations.value.slice(0, depth.value).map((g) => {
  const years = g.people.map((p) => Number((p.life || '').match(/\d{4}/)?.[0])).filter(Boolean);
  years.sort((a, b) => a - b);
  return {
    ...g,
    father: g.people.filter((p) => p.side === 'father'),
    mother: g.people.filter((p) => p.side === 'mother'),
    around: g.generation > 1 && years.length ? Math.round(years[Math.floor(years.length / 2)] / 10) * 10 : null,
  };
}));

// ---- Recherche ----------------------------------------------------------------
const query = ref('');
const people = ref(null);
const directory = usePeopleDirectory();
const loadPeople = async () => {
  try {
    people.value ??= await directory.load();
  } catch (e) {
    console.error('Annuaire indisponible :', e);
    people.value = [];
  }
};
const results = computed(() => (people.value && query.value.trim() ? searchPeople(query.value, people.value.filter((p) => !p.elsewhere)).slice(0, 12) : []));
const pickFound = (p) => {
  query.value = '';
  document.activeElement?.blur();
  motion.value = 'tree-fade';
  show(p.id);
};

defineExpose({ show, selfId });
</script>

<style scoped>
.tree-join {
  display: block;
  width: 2px;
  height: 18px;
  margin: 2px auto;
  background: var(--color-surface-500);
}
/* Un couple au-dessus de son enfant : le trait part des deux et descend au milieu. */
.tree-couple { display: block; position: relative; height: 18px; margin: 1px 0; }
.tree-couple::before, .tree-couple::after { content: ''; position: absolute; }
.tree-couple::before {
  left: 25%; right: 25%; top: 0; height: 9px;
  border: 2px solid var(--color-surface-500); border-top: 0;
}
.tree-couple::after { left: calc(50% - 1px); top: 9px; bottom: 0; width: 2px; background: var(--color-surface-500); }
.tree-fade-enter-active, .tree-fade-leave-active,
.tree-up-enter-active, .tree-up-leave-active,
.tree-down-enter-active, .tree-down-leave-active { transition: opacity .16s ease, transform .16s ease; }
.tree-fade-enter-from, .tree-fade-leave-to, .tree-up-enter-from, .tree-up-leave-to, .tree-down-enter-from, .tree-down-leave-to { opacity: 0; }
/* Vers un parent, l'arbre descend ; vers un enfant, il remonte. */
.tree-up-enter-from { transform: translateY(-24px); }
.tree-up-leave-to { transform: translateY(24px); }
.tree-down-enter-from { transform: translateY(24px); }
.tree-down-leave-to { transform: translateY(-24px); }
@media (prefers-reduced-motion: reduce) {
  [class*='tree-'] { transition: none !important; }
}
</style>
