<template>
  <div class="bg-white rounded-xl border border-surface-200 shadow-xs p-6">
    <div class="flex items-center justify-between mb-4">
      <h2 class="text-lg font-semibold text-surface-900">{{ $t('Personnes') }}</h2>
      <button
        @click="showCreateModal = true"
        class="max-sm:min-h-10 text-sm font-semibold text-brand-700 dark:text-brand-300 hover:underline"
      >
        {{ $t('+ Nouvelle personne') }}
      </button>
    </div>

    <!-- Current people -->
    <div v-if="mediaPeople.length > 0" class="flex flex-wrap gap-2 mb-3">
      <span
        v-for="person in mediaPeople"
        :key="person.id"
        class="inline-flex items-center gap-2 px-3 py-0.5 min-h-9 rounded-full text-sm font-medium bg-brand-100 text-brand-700"
      >
        <PersonAvatar :person="person" :size="5" fallback-class="bg-brand-200 text-brand-800 font-bold" />
        <span :title="person.restricted ? $t('Fiche d\'un autre cercle') : undefined">{{ personLabel(person) }}</span>
        <button
          v-if="!person.restricted"
          @click="removePerson(person)"
          class="-mr-2 w-8 h-8 rounded-full flex items-center justify-center hover:text-red-600 dark:hover:text-red-400 hover:bg-black/5 transition"
          :aria-label="$t('Retirer cette personne')"
          type="button"
          :title="$t('Retirer cette personne')"
        >
          <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
          </svg>
        </button>
      </span>
    </div>

    <div v-else class="text-sm text-surface-500 mb-3">
      {{ $t('Aucune personne identifiée') }}
    </div>

    <!-- Add person input -->
    <div class="relative">
      <input
        v-model="searchQuery"
        @focus="showSuggestions = true"
        @blur="handleBlur"
        @input="filterPeople"
        @keydown.enter.prevent="selectFirstSuggestion"
        @keydown.escape="showSuggestions = false"
        type="text"
        :placeholder="$t('Ajouter une personne...')"
        class="w-full px-4 py-2 pr-10 border border-surface-300 rounded-lg focus:ring-2 focus:ring-brand-500 focus:border-transparent text-sm"
      />
      <div class="absolute inset-y-0 right-0 flex items-center pr-3 pointer-events-none">
        <svg class="w-4 h-4 text-surface-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z" />
        </svg>
      </div>

      <!-- Suggestions dropdown -->
      <div
        v-if="showSuggestions && filteredPeople.length > 0"
        class="absolute z-10 w-full mt-1 bg-white border border-surface-200 rounded-lg shadow-lg max-h-48 overflow-auto"
      >
        <button
          v-for="person in filteredPeople"
          :key="person.id"
          @mousedown.prevent="addPerson(person)"
          type="button"
          class="w-full px-4 py-2 text-left hover:bg-surface-50 transition flex items-center gap-2"
        >
          <PersonAvatar :person="person" :size="6" />
          <span class="text-sm text-surface-900">{{ personLabel(person) }}</span>
          <span v-if="person.onAlbum" class="text-xs text-surface-400">· {{ $t("sur l'album") }}</span>
          <span v-else-if="person.elsewhere" class="text-xs text-surface-400">· {{ person.elsewhere_label }}</span>
          <span v-if="person.media_count != null" class="text-xs text-surface-500 ml-auto">{{ $tc(':count média|:count médias', person.media_count) }}</span>
        </button>
      </div>

      <!-- No results -->
      <div
        v-if="showSuggestions && searchQuery && filteredPeople.length === 0 && availablePeople.length > 0"
        class="absolute z-10 w-full mt-1 bg-white border border-surface-200 rounded-lg shadow-lg p-4 text-center text-sm text-surface-500"
      >
        <p>{{ $t('Aucune personne trouvée pour ":query"', { query: searchQuery }) }}</p>
        <button
          @mousedown.prevent="showCreateModal = true"
          class="mt-2 text-brand-600 hover:text-brand-800"
        >
          {{ $t('Créer ":name"', { name: searchQuery }) }}
        </button>
      </div>
    </div>

    <!-- Create Person Modal -->
    <PersonFormModal
      v-if="showCreateModal"
      :initial-name="searchQuery"
      @close="showCreateModal = false"
      @created="handlePersonCreated"
    />
  </div>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue';
import axios from 'axios';
import PersonFormModal from '@/Components/PersonFormModal.vue';
import PersonAvatar from '@/Components/PersonAvatar.vue';
import { personLabel } from '@/utils/personName';
import { searchPeople } from '@/utils/personSearch';
import { useToast } from '@/Composables/useToast';
import { usePeopleDirectory } from '@/Composables/usePeopleDirectory';
import { useBringIn } from '@/Composables/useBringIn';
import { t } from '@/i18n';

const toast = useToast();
const peopleDirectory = usePeopleDirectory();
const { confirmBringIn } = useBringIn();

const props = defineProps({
  mediaId: {
    type: String,
    required: true,
  },
  initialPeople: {
    type: Array,
    default: () => [],
  },
  // Déjà identifiés dans un album de la photo : [{ id, name }]
  albumPeople: {
    type: Array,
    default: () => [],
  },
});

const emit = defineEmits(['people-updated']);

const mediaPeople = ref([...props.initialPeople]);
const availablePeople = ref([]);
const searchQuery = ref('');
const showSuggestions = ref(false);
const showCreateModal = ref(false);
const loading = ref(false);

// Sans recherche : les présents sur l'album (même d'un autre cercle), puis
// les fiches du cercle courant. Les fiches des autres cercles (« elsewhere »)
// ne viennent qu'en tapant leur nom (éviter un doublon, avec la proposition
// de les ajouter au cercle).
const filteredPeople = computed(() => {
  const attachedIds = new Set(mediaPeople.value.map(p => p.id));
  const albumIds = new Set(props.albumPeople.map(p => p.id));
  const byId = new Map(availablePeople.value.map(p => [p.id, p]));
  const onAlbum = props.albumPeople
    .filter(p => !attachedIds.has(p.id))
    .map(p => ({ ...(byId.get(p.id) || p), elsewhere: false, onAlbum: true }));

  if (searchQuery.value) {
    const pool = [...onAlbum, ...availablePeople.value.filter(p => !attachedIds.has(p.id) && !albumIds.has(p.id))];
    // Insensible aux accents + tolérant aux fautes (helper partagé).
    return searchPeople(searchQuery.value, pool, person => person.name).slice(0, 10);
  }

  const circle = availablePeople.value.filter(p => !p.elsewhere && !attachedIds.has(p.id) && !albumIds.has(p.id));
  return [...onAlbum, ...circle].slice(0, 10);
});

// Annuaire partagé (une requête pour toute la page) ; `force` après une
// création pour que la nouvelle fiche apparaisse.
const loadAvailablePeople = async ({ force = false } = {}) => {
  try {
    availablePeople.value = await (force ? peopleDirectory.refresh() : peopleDirectory.load());
  } catch (error) {
    console.error('Error loading people:', error);
  }
};

const addPerson = async (person) => {
  if (loading.value) return;
  // Fiche d'un autre cercle : proposer de l'ajouter au cercle courant.
  if ((await confirmBringIn(person)) === 'cancel') return;

  loading.value = true;
  try {
    await axios.post('/people/attach', {
      media_id: props.mediaId,
      person_id: person.id,
    });

    mediaPeople.value.push(person);
    searchQuery.value = '';
    showSuggestions.value = false;
    emit('people-updated', mediaPeople.value);
  } catch (error) {
    toast.error(error.response?.data?.message || t('Impossible d\'ajouter cette personne.'));
  } finally {
    loading.value = false;
  }
};

const removePerson = async (person) => {
  if (loading.value) return;

  loading.value = true;
  try {
    await axios.post('/people/detach', {
      media_id: props.mediaId,
      person_id: person.id,
    });

    mediaPeople.value = mediaPeople.value.filter(p => p.id !== person.id);
    emit('people-updated', mediaPeople.value);
  } catch (error) {
    toast.error(error.response?.data?.message || t('Impossible de retirer cette personne.'));
  } finally {
    loading.value = false;
  }
};

const filterPeople = () => {
  showSuggestions.value = true;
};

const handleBlur = () => {
  setTimeout(() => {
    showSuggestions.value = false;
  }, 200);
};

const selectFirstSuggestion = () => {
  if (filteredPeople.value.length > 0) {
    addPerson(filteredPeople.value[0]);
  }
};

const handlePersonCreated = async (person) => {
  showCreateModal.value = false;
  searchQuery.value = '';
  await loadAvailablePeople({ force: true });
  await addPerson(person);
};

onMounted(() => {
  loadAvailablePeople();
});
</script>
