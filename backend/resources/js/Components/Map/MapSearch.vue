<template>
  <!-- Un seul champ : les albums de la carte d'abord (immédiat), puis les
       lieux du monde. -->
  <div>
    <label class="flex items-center gap-2.5 h-11 px-3.5 rounded-xl bg-white border border-surface-400 text-surface-500 focus-within:border-brand-500 focus-within:ring-2 focus-within:ring-brand-500/20">
      <svg class="w-4 h-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" d="M21 21l-5-5m2-5a7 7 0 11-14 0 7 7 0 0114 0z" /></svg>
      <span class="sr-only">{{ $t('Chercher un lieu ou un album') }}</span>
      <input
        ref="input"
        v-model="query"
        type="search"
        :placeholder="$t('Un lieu ou un album…')"
        class="w-full border-0 bg-transparent p-0 text-base lg:text-sm text-surface-900 outline-none focus:outline-none focus:ring-0"
        @keydown.enter.prevent="pickFirst"
      />
    </label>

    <div v-if="query.trim().length >= 2" class="mt-2 max-h-[50vh] overflow-y-auto rounded-xl border border-surface-200 bg-white divide-y divide-surface-100">
      <button
        v-for="a in albumHits"
        :key="a.id"
        type="button"
        class="w-full flex items-center gap-3 px-3 py-2 min-h-11 text-left hover:bg-surface-50"
        @click="pick('album', a)"
      >
        <img v-if="a.thumb" :src="a.thumb" alt="" class="w-10 h-10 rounded-lg object-cover bg-surface-200 shrink-0" loading="lazy" />
        <span class="min-w-0">
          <span class="block text-sm font-semibold text-surface-900 truncate">{{ a.title }}</span>
          <span class="block text-xs text-surface-500 truncate">{{ [a.place, a.when].filter(Boolean).join(' · ') }}</span>
        </span>
      </button>
      <button
        v-for="p in places"
        :key="p.id"
        type="button"
        class="w-full flex items-center gap-3 px-3 py-2 min-h-11 text-left hover:bg-surface-50"
        @click="pick('place', p)"
      >
        <span class="w-10 h-10 rounded-lg bg-surface-100 text-surface-600 flex items-center justify-center shrink-0" aria-hidden="true">
          <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M12 21s7-6.3 7-11.5a7 7 0 10-14 0C5 14.7 12 21 12 21z" /><circle cx="12" cy="9.5" r="2.5" /></svg>
        </span>
        <span class="text-sm text-surface-800 line-clamp-2">{{ p.label }}</span>
      </button>
      <p v-if="failed" class="px-3 py-3 text-sm text-red-600 dark:text-red-400" role="alert">{{ $t("La recherche de lieu n'a pas abouti. Réessayez dans un instant.") }}</p>
      <p v-else-if="searching" class="px-3 py-3 text-sm text-surface-500">{{ $t('Recherche…') }}</p>
      <p v-else-if="!albumHits.length && !places.length && query.trim() === answered" class="px-3 py-3 text-sm text-surface-500">{{ $t('Aucun résultat pour « :query »', { query: query.trim() }) }}</p>
    </div>
  </div>
</template>

<script setup>
import { ref, computed, watch, onMounted, onBeforeUnmount } from 'vue';
import axios from 'axios';

const props = defineProps({
  albums: { type: Array, required: true },
  autofocus: { type: Boolean, default: false },
});
const emit = defineEmits(['album', 'place']);

const input = ref(null);
const query = ref('');
const places = ref([]);
const searching = ref(false);
const failed = ref(false);
const answered = ref('');

const fold = (v) => String(v ?? '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
const albumHits = computed(() => {
  const words = fold(query.value).split(/\s+/).filter(Boolean);
  if (!words.length) return [];
  return props.albums.filter((a) => { const text = fold(`${a.title} ${a.place || ''}`); return words.every((w) => text.includes(w)); }).slice(0, 6);
});

let timer = 0;
let request = 0;
watch(query, (value) => {
  clearTimeout(timer);
  const q = value.trim();
  const id = ++request;
  places.value = [];
  failed.value = false;
  searching.value = q.length >= 3;
  if (q.length < 3) { answered.value = q; return; }
  timer = setTimeout(async () => {
    try {
      const { data } = await axios.get('/map/search', { params: { query: q } });
      if (id !== request) return;
      places.value = (Array.isArray(data) ? data : []).slice(0, 5).map((r) => ({ id: r.place_id, label: r.display_name, lat: Number(r.lat), lng: Number(r.lon) }));
    } catch {
      if (id === request) failed.value = true;
    } finally {
      if (id === request) { searching.value = false; answered.value = q; }
    }
  }, 500);
});

function pick(kind, value) {
  emit(kind, value);
  query.value = '';
}
function pickFirst() {
  if (albumHits.value[0]) pick('album', albumHits.value[0]);
  else if (places.value[0]) pick('place', places.value[0]);
}

onMounted(() => { if (props.autofocus) input.value?.focus(); });
onBeforeUnmount(() => { clearTimeout(timer); request++; });
</script>
