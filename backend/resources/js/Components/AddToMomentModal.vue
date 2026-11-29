<template>
  <!-- « Ajouter à un moment » : les moments (naissance et décès compris) des
       personnes identifiées sur la photo ou le document. -->
  <BaseModal v-if="open" max-width="lg" panel-class="max-h-[80vh] flex flex-col" :title="$t('Ajouter à un moment')" @close="$emit('close')">
    <div class="flex-1 overflow-y-auto px-6 py-4">
      <p v-if="loading" class="text-sm text-surface-500">{{ $t('Chargement…') }}</p>
      <p v-else-if="!people.length" class="text-sm text-surface-600">
        {{ $t('Identifiez d’abord les personnes de ce document (« Personnes ») : leurs moments apparaîtront ici.') }}
      </p>
      <div v-for="p in people" :key="p.id" class="mb-5 last:mb-0">
        <h3 class="text-sm font-semibold text-surface-900 mb-2">{{ p.name }}</h3>
        <ul class="flex flex-col gap-1.5">
          <li v-for="m in p.moments" :key="m.life_event_id || `${p.id}-${m.kind}`" class="flex items-center justify-between gap-3 rounded-lg border border-surface-200 px-3 py-2">
            <span class="min-w-0 text-sm">
              <span class="mr-1">{{ kindIcon(m.kind) }}</span>
              <span class="font-medium text-surface-900">{{ m.title }}</span>
              <span v-if="m.date" class="text-surface-500"> · {{ formatDate(m.date) }}</span>
            </span>
            <span v-if="m.added" class="shrink-0 text-xs font-semibold text-green-700 dark:text-green-400">✓ {{ $t('Déjà dedans') }}</span>
            <button
              v-else-if="canEdit"
              type="button"
              class="shrink-0 btn-secondary btn-sm"
              :disabled="busy"
              @click="add(p, m)"
            >
              {{ $t('Ajouter') }}
            </button>
          </li>
          <li v-if="!p.moments.length" class="text-sm text-surface-500">{{ $t('Pas encore de moment sur sa frise.') }}</li>
        </ul>
      </div>
    </div>
  </BaseModal>
</template>

<script setup>
import { ref, watch } from 'vue';
import axios from 'axios';
import BaseModal from '@/Components/BaseModal.vue';
import { useToast } from '@/Composables/useToast';
import { kindIcon } from '@/utils/lifeStory';
import { formatDate } from '@/utils/format';
import { t } from '@/i18n';

const props = defineProps({
  open: { type: Boolean, default: false },
  mediaId: { type: String, required: true },
});
const emit = defineEmits(['close', 'added']);
const toast = useToast();

const loading = ref(false);
const busy = ref(false);
const people = ref([]);
const canEdit = ref(false);

const load = async () => {
  loading.value = true;
  try {
    const { data } = await axios.get(`/media/${props.mediaId}/moments/targets`);
    people.value = data.people;
    canEdit.value = data.can_edit;
  } catch (error) {
    toast.error(t('Impossible de charger les moments.'));
  } finally {
    loading.value = false;
  }
};
watch(() => props.open, (v) => { if (v) load(); }, { immediate: true });

const add = async (person, moment) => {
  busy.value = true;
  try {
    const payload = moment.life_event_id ? { life_event_id: moment.life_event_id } : { person_id: person.id, kind: moment.kind };
    const { data } = await axios.post(`/media/${props.mediaId}/moments`, payload);
    moment.added = true;
    toast.success(data.message);
    emit('added');
  } catch (error) {
    toast.error(error.response?.data?.message || t('Impossible d’ajouter à ce moment.'));
  } finally {
    busy.value = false;
  }
};
</script>
