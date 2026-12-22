<template>
  <div class="bg-white rounded-xl border border-surface-200 shadow-xs p-4 sm:p-6">
    <h2 class="text-lg font-semibold text-surface-900">{{ $t('Lieu') }}</h2>
    <p class="mt-1 text-[15px]" :class="point ? 'text-surface-800' : 'text-surface-600'">{{ label }}</p>
    <div v-if="point || canEdit" class="mt-3 flex flex-wrap gap-2">
      <Link v-if="point" :href="mapHref" class="btn-secondary min-h-11">{{ $t('Voir sur la carte') }}</Link>
      <button v-if="canEdit" type="button" class="min-h-11" :class="point ? 'btn-ghost' : 'btn-primary'" @click="edit">{{ point ? $t('Modifier') : $t('Placer cette photo') }}</button>
      <button v-if="point && canEdit" type="button" class="btn-ghost min-h-11 text-red-600 dark:text-red-400" @click="remove">{{ $t('Retirer') }}</button>
    </div>

    <GeolocatePickerModal
      v-if="picking"
      :title="$t('Où a été prise cette photo ?')"
      :description="$t('Cherchez une ville ou une adresse, ou touchez la carte.')"
      :apply-label="$t('Placer ici')"
      :initial="point"
      :saving="saving"
      :error-message="error"
      @close="picking = false"
      @apply="save"
    />
  </div>
</template>

<script setup>
// Lieu d'un média, en clair (« Sampigny ») : jamais de latitude à lire ni à
// taper. Placer, déplacer, retirer : tout membre qui voit la photo (journalisé).
import { ref, computed, watch, defineAsyncComponent } from 'vue';
import { Link } from '@inertiajs/vue3';
import axios from 'axios';
import { apiError } from '@/utils/apiError';
import { useToast } from '@/Composables/useToast';
import { useConfirm } from '@/Composables/useConfirm';
import { t } from '@/i18n';

const GeolocatePickerModal = defineAsyncComponent(() => import('@/Components/GeolocatePickerModal.vue'));

const props = defineProps({
  mediaId: { type: String, required: true },
  canEdit: { type: Boolean, default: true },
  latitude: { type: Number, default: null },
  longitude: { type: Number, default: null },
  // Nom de la commune (serveur) ; absent tant qu'il n'est pas résolu.
  place: { type: String, default: null },
});
const emit = defineEmits(['changed']);
const toast = useToast();
const { confirm } = useConfirm();

const point = ref(null);
const name = ref(null);
watch(() => [props.latitude, props.longitude, props.place], ([lat, lng, place]) => {
  point.value = lat === null || lat === undefined || lng === null || lng === undefined ? null : { lat: Number(lat), lng: Number(lng) };
  name.value = place;
}, { immediate: true });

const label = computed(() => (point.value ? (name.value || t('Placée sur la carte')) : t('Pas encore de lieu.')));
const mapHref = computed(() => `/map?point=${point.value.lat.toFixed(5)},${point.value.lng.toFixed(5)}`);

const picking = ref(false);
const saving = ref(false);
const error = ref(null);
const edit = () => { error.value = null; picking.value = true; };
defineExpose({ edit });

async function save({ latitude, longitude }) {
  saving.value = true;
  error.value = null;
  try {
    const { data } = await axios.post(`/map/media/${props.mediaId}/geolocation`, { latitude, longitude });
    point.value = { lat: latitude, lng: longitude };
    name.value = data.place ?? null;
    picking.value = false;
    emit('changed', { point: point.value, place: name.value });
    toast.success(name.value ? t('Photo placée à :place.', { place: name.value }) : t('Photo placée sur la carte.'));
  } catch (e) {
    error.value = apiError(e, t('Erreur lors de la sauvegarde'));
  } finally {
    saving.value = false;
  }
}

async function remove() {
  const ok = await confirm({
    title: t('Retirer le lieu'),
    message: t('La photo n’aura plus de lieu. Elle reste dans vos albums.'),
    confirmLabel: t('Retirer'),
    danger: true,
  });
  if (!ok) return;
  try {
    await axios.delete(`/map/media/${props.mediaId}/geolocation`);
    point.value = null;
    name.value = null;
    emit('changed', { point: null, place: null });
    toast.success(t('Lieu retiré.'));
  } catch (e) {
    toast.error(apiError(e, t('Erreur lors de la suppression')));
  }
}
</script>
