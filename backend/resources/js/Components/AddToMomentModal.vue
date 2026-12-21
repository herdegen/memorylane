<template>
  <!-- « Ajouter à un moment » : choisir la personne, puis le moment de sa
       frise (naissance et décès compris). Trois usages :
       - une photo ou un document (mediaId) : les personnes identifiées dessus
         sont proposées d'emblée ;
       - une sélection de photos et documents (mediaIds) ;
       - un album entier (albumId) : il devient la galerie du moment. -->
  <BaseModal v-if="open" max-width="lg" panel-class="max-h-[85vh] flex flex-col" :title="title || $t('Ajouter à un moment')" @close="$emit('close')">
    <div class="flex-1 overflow-y-auto px-4 sm:px-6 py-4 space-y-5">
      <p v-if="albumId" class="text-sm text-surface-600">
        {{ $t('L’album deviendra la galerie du moment choisi, sur la frise de la personne.') }}
      </p>

      <!-- Chercher une personne (toute fiche visible) -->
      <div>
        <label for="moment-person-search" class="block text-sm font-medium text-surface-700 mb-1">{{ $t('Sur la frise de…') }}</label>
        <input
          id="moment-person-search"
          v-model="query"
          type="search"
          class="form-input"
          autocomplete="off"
          :placeholder="$t('Rechercher une personne…')"
          @input="search"
        />
        <ul v-if="results.length" class="mt-1 rounded-lg border border-surface-200 bg-white shadow-warm-md max-h-56 overflow-y-auto">
          <li v-for="p in results" :key="p.id">
            <button type="button" class="w-full text-left px-3 py-2.5 text-sm text-surface-900 hover:bg-surface-50" @click="choose(p)">
              {{ p.name }}
              <span v-if="p.birth_date" class="text-surface-400">({{ String(p.birth_date).substring(0, 4) }})</span>
            </button>
          </li>
        </ul>
        <p v-else-if="searched && query.trim().length >= 2" class="text-xs text-surface-500 mt-1">{{ $t('Aucune personne trouvée') }}</p>
      </div>

      <!-- Suggestions (participants de l'album…) pas encore ouvertes -->
      <div v-if="chips.length">
        <p class="text-xs font-semibold uppercase tracking-wide text-surface-500 mb-1.5">{{ $t('Suggestions') }}</p>
        <div class="flex flex-wrap gap-1.5">
          <button
            v-for="c in chips"
            :key="c.id"
            type="button"
            class="px-3 py-1.5 rounded-full border border-surface-300 bg-white text-sm text-surface-700 hover:bg-surface-50"
            @click="choose(c)"
          >
            {{ c.name }}
          </button>
        </div>
      </div>

      <p v-if="loading" class="text-sm text-surface-500">{{ $t('Chargement…') }}</p>
      <p v-else-if="!people.length && !chips.length" class="text-sm text-surface-600">
        {{ albumId ? $t('Cherchez la personne dont la frise doit accueillir cet album.') : $t('Cherchez la personne dont la frise doit accueillir ce document ou cette photo.') }}
      </p>

      <!-- Moments des personnes choisies -->
      <div v-for="p in people" :key="p.id">
        <h3 class="text-sm font-semibold text-surface-900 mb-2">{{ p.name }}</h3>
        <ul class="flex flex-col gap-1.5">
          <li
            v-for="m in visibleMoments(p)"
            :key="m.life_event_id || `${p.id}-${m.kind}`"
            class="flex items-center justify-between gap-3 rounded-lg border border-surface-200 px-3 py-2"
          >
            <span class="min-w-0 text-sm">
              <span class="mr-1" aria-hidden="true">{{ kindIcon(m.kind) }}</span>
              <span class="font-medium text-surface-900">{{ m.title }}</span>
              <span v-if="m.date" class="text-surface-500"> · {{ formatDate(m.date) }}</span>
              <span v-if="albumId && m.album && !m.added" class="block text-xs text-surface-500 truncate">
                {{ m.album.name ? $t('Déjà lié à « :name »', { name: m.album.name }) : $t('Déjà lié à un autre album') }}
              </span>
            </span>
            <Link
              v-if="m.added"
              :href="momentUrl(p.id, m.life_event_id || m.kind)"
              class="shrink-0 text-xs font-semibold text-green-700 dark:text-green-400 hover:underline"
              :title="$t('Voir sur la frise')"
            >
              ✓ {{ albumId ? $t('Déjà lié') : $t('Déjà dedans') }}
            </Link>
            <button
              v-else-if="p.canEdit && !(albumId && m.album && !m.album.id)"
              type="button"
              class="shrink-0 btn-secondary btn-sm"
              :disabled="busy"
              @click="add(p, m)"
            >
              {{ albumId ? (m.album ? $t('Remplacer') : $t('Rattacher')) : $t('Ajouter') }}
            </button>
          </li>
          <li v-if="!visibleMoments(p).length" class="text-sm text-surface-500">{{ $t('Pas encore de moment sur sa frise.') }}</li>
        </ul>
      </div>
    </div>
  </BaseModal>
</template>

<script setup>
import { ref, computed, watch } from 'vue';
import { Link } from '@inertiajs/vue3';
import axios from 'axios';
import BaseModal from '@/Components/BaseModal.vue';
import { useToast } from '@/Composables/useToast';
import { useConfirm } from '@/Composables/useConfirm';
import { usePeopleDirectory } from '@/Composables/usePeopleDirectory';
import { searchPeople } from '@/utils/personSearch';
import { kindIcon } from '@/utils/lifeStory';
import { momentUrl } from '@/utils/momentLink';
import { formatDate } from '@/utils/format';
import { t } from '@/i18n';

const props = defineProps({
  open: { type: Boolean, default: false },
  // Une photo ou un document (page du média)
  mediaId: { type: String, default: null },
  // Plusieurs photos ou documents (sélection d'un album)
  mediaIds: { type: Array, default: () => [] },
  // Un album entier : il devient la galerie du moment
  albumId: { type: String, default: null },
  // Personnes proposées d'emblée : [{ id, name }]
  suggestedPeople: { type: Array, default: () => [] },
  title: { type: String, default: '' },
});
const emit = defineEmits(['close', 'added']);
const toast = useToast();
const { confirm } = useConfirm();
const directory = usePeopleDirectory();

const loading = ref(false);
const busy = ref(false);
// Personnes ouvertes : [{ id, name, canEdit, moments }]
const people = ref([]);
const query = ref('');
const results = ref([]);
const searched = ref(false);

// Ce qu'on range, pour savoir ce qui est « déjà dedans ».
const scope = computed(() => (props.albumId
  ? { album_id: props.albumId }
  : { media_ids: props.mediaId ? [props.mediaId] : props.mediaIds }));

// Un album ne se lie qu'à un vrai moment (pas aux cartes Naissance / Décès).
const visibleMoments = (p) => (props.albumId ? p.moments.filter((m) => m.life_event_id) : p.moments);

const chips = computed(() => props.suggestedPeople.filter((s) => !people.value.some((p) => p.id === s.id)).slice(0, 12));

const load = async () => {
  people.value = [];
  query.value = '';
  results.value = [];
  searched.value = false;
  if (!props.mediaId) return;
  loading.value = true;
  try {
    const { data } = await axios.get(`/media/${props.mediaId}/moments/targets`);
    people.value = data.people.map((p) => ({ ...p, canEdit: data.can_edit }));
  } catch (error) {
    toast.error(t('Impossible de charger les moments.'));
  } finally {
    loading.value = false;
  }
};
watch(() => props.open, (v) => { if (v) load(); }, { immediate: true });

// Recherche locale dans l'annuaire des fiches (accents et fautes tolérés).
const search = async () => {
  const q = query.value.trim();
  if (q.length < 2) {
    results.value = [];
    searched.value = false;
    return;
  }
  let all = [];
  try {
    all = await directory.load();
  } catch {
    all = [];
  }
  if (query.value.trim() !== q) return;
  results.value = searchPeople(q, all, (p) => p.name).slice(0, 8);
  searched.value = true;
};

// Ouvre les moments d'une personne (en tête de liste).
const choose = async (person) => {
  query.value = '';
  results.value = [];
  searched.value = false;
  loading.value = true;
  try {
    const { data } = await axios.get(`/people/${person.id}/moments`, { params: scope.value });
    people.value = [
      { id: data.person.id, name: data.person.name, canEdit: data.can_edit, moments: data.moments },
      ...people.value.filter((p) => p.id !== data.person.id),
    ];
  } catch (error) {
    toast.error(error.response?.data?.message || t('Impossible de charger les moments.'));
  } finally {
    loading.value = false;
  }
};

const add = async (person, moment) => {
  if (props.albumId && moment.album) {
    const ok = await confirm({
      title: t('Remplacer l’album du moment'),
      message: t('« :moment » est déjà lié à l’album « :album ». Le remplacer par celui-ci ?', { moment: moment.title, album: moment.album.name }),
      confirmLabel: t('Remplacer'),
    });
    if (!ok) return;
  }
  busy.value = true;
  try {
    const target = moment.life_event_id ? { life_event_id: moment.life_event_id } : { person_id: person.id, kind: moment.kind };
    let data;
    if (props.albumId) {
      ({ data } = await axios.put(`/life-events/${moment.life_event_id}/album`, { album_id: props.albumId }));
    } else if (props.mediaId) {
      ({ data } = await axios.post(`/media/${props.mediaId}/moments`, target));
    } else {
      ({ data } = await axios.post('/moments/media', { ...target, media_ids: props.mediaIds }));
    }
    moment.added = true;
    toast.success(data.message);
    emit('added', { personId: person.id, moment });
  } catch (error) {
    toast.error(error.response?.data?.message || t('Impossible d’ajouter à ce moment.'));
  } finally {
    busy.value = false;
  }
};
</script>
