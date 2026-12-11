<template>
  <div v-if="items.length" class="rounded-2xl border border-brand-200 bg-brand-50 p-5 dark:border-brand-500/30 dark:bg-brand-500/10">
    <h2 class="font-semibold text-surface-900">{{ $t('Invitation dans un cercle') }}</h2>
    <ul class="mt-3 space-y-4">
      <li v-for="item in items" :key="item.id">
        <p class="text-sm text-surface-800">
          {{ item.by ? $t(':name vous invite dans « :circle ».', { name: item.by, circle: item.circle }) : $t('Vous êtes invité(e) dans « :circle ».', { circle: item.circle }) }}
        </p>
        <p class="mt-0.5 text-sm text-surface-600">{{ $t('Si vous acceptez, les membres du cercle verront votre fiche et ce que vous y partagez.') }}</p>
        <div class="mt-2 flex flex-wrap gap-2">
          <button type="button" class="rounded-md bg-brand-600 px-3 py-1.5 text-sm font-semibold text-white hover:bg-brand-700 disabled:opacity-60" :disabled="busy === item.id" @click="answer(item, 'accept')">{{ $t('Accepter') }}</button>
          <button type="button" class="rounded-md px-3 py-1.5 text-sm font-semibold text-surface-700 hover:bg-surface-100 disabled:opacity-60" :disabled="busy === item.id" @click="answer(item, 'decline')">{{ $t('Refuser') }}</button>
        </div>
      </li>
    </ul>
  </div>
</template>

<script setup>
import { ref } from 'vue';
import { router } from '@inertiajs/vue3';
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

const answer = async (item, choice) => {
  busy.value = item.id;
  try {
    const { data } = await axios.post(`/circle-invitations/${item.id}/${choice}`);
    items.value = items.value.filter((i) => i.id !== item.id);
    toast.success(data.message);
    if (data.url) router.visit(data.url);
  } catch (error) {
    toast.error(apiError(error, t('Impossible d’enregistrer votre réponse.')));
  } finally {
    busy.value = null;
  }
};
</script>
