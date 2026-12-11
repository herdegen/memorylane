<template>
  <div v-if="items.length" class="rounded-2xl border border-brand-200 bg-brand-50 p-5 dark:border-brand-500/30 dark:bg-brand-500/10">
    <h2 class="font-semibold text-surface-900">{{ $t('Identifications à confirmer') }}</h2>
    <p class="mt-1 text-sm text-surface-600">{{ $t('Ces personnes se sont reconnues sur vos photos. Confirmer leur donne accès à la photo, et à l’album s’il est partagé avec les personnes identifiées.') }}</p>
    <ul class="mt-4 space-y-3">
      <li v-for="item in items" :key="item.media_id + item.person_id" class="flex items-center gap-3">
        <Link :href="`/media/${item.media_id}`" class="shrink-0">
          <img :src="item.thumbnail_url" alt="" class="h-14 w-14 rounded-lg object-cover" />
        </Link>
        <div class="min-w-0 flex-1">
          <p class="text-sm text-surface-800">
            {{ item.name }}<span v-if="item.albums.length" class="text-surface-500"> · {{ item.albums.join(', ') }}</span>
          </p>
          <div class="mt-1 flex flex-wrap gap-2">
            <button type="button" class="rounded-md bg-brand-600 px-3 py-1.5 text-sm font-semibold text-white hover:bg-brand-700 disabled:opacity-60" :disabled="busy === item" @click="decide(item, true)">{{ $t('C’est bien cette personne') }}</button>
            <button type="button" class="rounded-md px-3 py-1.5 text-sm font-semibold text-surface-700 hover:bg-surface-100 disabled:opacity-60" :disabled="busy === item" @click="decide(item, false)">{{ $t('Non, retirer') }}</button>
          </div>
        </div>
      </li>
    </ul>
  </div>
</template>

<script setup>
import { ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import axios from 'axios';
import { useToast } from '@/Composables/useToast';
import { apiError } from '@/utils/apiError';
import { t } from '@/i18n';

const props = defineProps({
  initialItems: { type: Array, default: () => [] },
});

const toast = useToast();
const items = ref([...props.initialItems]);
const busy = ref(null);

const decide = async (item, confirm) => {
  busy.value = item;
  try {
    const { data } = await axios.post(`/media/${item.media_id}/self-tags/${item.person_id}`, { confirm });
    items.value = items.value.filter((i) => i !== item);
    toast.success(data.message);
  } catch (error) {
    toast.error(apiError(error, t('Impossible d’enregistrer votre réponse.')));
  } finally {
    busy.value = null;
  }
};
</script>
