<template>
  <!-- Albums sans lieu : on les place un par un, la liste raccourcit. -->
  <BaseModal v-if="!placing" max-width="lg" :title="$t('Placer des albums sur la carte')" @close="$emit('close')">
    <div class="p-4 sm:p-6">
      <template v-if="albums.length">
        <p class="text-sm text-surface-600 mb-3">{{ $t('Ces albums n’ont pas encore de lieu. Choisissez-en un, puis touchez l’endroit sur la carte.') }}</p>
        <ul class="divide-y divide-surface-100">
          <li v-for="a in albums" :key="a.id">
            <button type="button" class="w-full flex items-center gap-3 py-2 min-h-16 text-left rounded-lg hover:bg-surface-50" @click="error = null; placing = a">
              <span class="w-12 h-12 rounded-xl bg-surface-200 overflow-hidden shrink-0"><img v-if="a.thumb" :src="a.thumb" alt="" class="w-full h-full object-cover" loading="lazy" /></span>
              <span class="flex-1 min-w-0">
                <span class="block text-[15px] font-semibold text-surface-900 truncate">{{ a.title }}</span>
                <span class="block text-xs text-surface-500 truncate">{{ a.sub }}</span>
              </span>
              <span class="shrink-0 text-sm font-semibold text-brand-700 dark:text-brand-300 pr-1">{{ $t('Placer') }}</span>
            </button>
          </li>
        </ul>
      </template>
      <p v-else class="py-6 text-center text-surface-700">{{ $t('Tous vos albums sont sur la carte.') }}</p>
    </div>
    <template #footer>
      <button type="button" class="btn-secondary" @click="$emit('close')">{{ $t('Fermer') }}</button>
    </template>
  </BaseModal>

  <GeolocatePickerModal
    v-else
    :title="$t('Où est « :name » ?', { name: placing.title })"
    :description="$t('Cherchez une ville ou une adresse, ou touchez la carte.')"
    :apply-label="$t('Placer ici')"
    :saving="saving"
    :error-message="error"
    @close="placing = null"
    @apply="place"
  />
</template>

<script setup>
import { ref, defineAsyncComponent } from 'vue';
import axios from 'axios';
import BaseModal from '@/Components/BaseModal.vue';
import { apiError } from '@/utils/apiError';
import { useToast } from '@/Composables/useToast';
import { t } from '@/i18n';

const GeolocatePickerModal = defineAsyncComponent(() => import('@/Components/GeolocatePickerModal.vue'));

defineProps({ albums: { type: Array, required: true } });
const emit = defineEmits(['close', 'placed']);
const toast = useToast();

const placing = ref(null);
const saving = ref(false);
const error = ref(null);

async function place({ latitude, longitude }) {
  if (saving.value) return;
  saving.value = true;
  error.value = null;
  const album = placing.value;
  try {
    await axios.post(`/albums/${album.id}/geolocate`, { latitude, longitude });
    toast.success(t('« :name » est sur la carte.', { name: album.title }));
    placing.value = null;
    emit('placed', album.id);
  } catch (e) {
    error.value = apiError(e, t('Erreur lors de la géolocalisation.'));
  } finally {
    saving.value = false;
  }
}
</script>
