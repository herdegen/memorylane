<template>
  <!-- Choix d'un album : recherche sans accents, récemment modifiés d'abord. -->
  <div>
    <input
      v-if="albums.length > 6"
      v-model="search"
      type="search"
      :placeholder="$t('Chercher un album…')"
      :aria-label="$t('Chercher un album…')"
      class="form-input w-full mb-2"
    />
    <ul class="space-y-1.5 max-h-72 overflow-y-auto">
      <li v-for="album in found" :key="album.id">
        <button
          type="button"
          class="w-full min-h-12 flex items-center gap-3 px-2 py-1.5 rounded-lg border text-left transition"
          :class="modelValue === album.id
            ? 'border-brand-500 bg-brand-50 ring-1 ring-brand-500 dark:bg-brand-500/10'
            : 'border-surface-200 hover:border-surface-300 hover:bg-surface-50'"
          :aria-pressed="modelValue === album.id"
          @click="$emit('update:modelValue', album.id)"
        >
          <img v-if="album.cover_url" :src="album.cover_url" alt="" loading="lazy" class="w-10 h-10 rounded-md object-cover shrink-0" />
          <span v-else class="w-10 h-10 rounded-md bg-surface-100 shrink-0" aria-hidden="true"></span>
          <span class="min-w-0">
            <span class="block font-medium text-surface-800 truncate">{{ album.name }}</span>
            <span class="block text-xs text-surface-500 truncate">
              {{ $tc(':count média|:count médias', album.media_count || 0) }}<template v-if="albumOwnerFirstName(album)"> · {{ $t('album de :name', { name: albumOwnerFirstName(album) }) }}</template>
            </span>
          </span>
        </button>
      </li>
    </ul>
    <p v-if="!found.length" class="py-4 text-center text-sm text-surface-500">{{ $t('Aucun album ne correspond.') }}</p>
  </div>
</template>

<script setup>
import { ref, computed } from 'vue';
import { albumOwnerFirstName } from '@/utils/albums';
import { normalize } from '@/utils/personSearch';

const props = defineProps({
  modelValue: { type: String, default: null },
  albums: { type: Array, default: () => [] },
});
defineEmits(['update:modelValue']);

const search = ref('');
const found = computed(() => {
  const words = normalize(search.value).split(' ').filter(Boolean);
  return props.albums.filter((a) => {
    const name = normalize(a.name);
    return words.every((w) => name.includes(w));
  });
});
</script>
