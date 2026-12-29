<template>
  <div>
    <label class="block text-sm font-medium text-surface-700 mb-1">{{ label }}</label>

    <!-- Current selection -->
    <div v-if="currentPerson" class="flex items-center justify-between bg-surface-50 rounded-lg px-3 py-2">
      <Link :href="`/people/${currentPerson.id}`" class="text-sm text-brand-600 hover:text-brand-800 font-medium">
        {{ personLabel(currentPerson) }}
      </Link>
      <button @click="$emit('remove')" class="text-surface-400 hover:text-red-500 dark:hover:text-red-400 ml-2">
        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
        </svg>
      </button>
    </div>

    <!-- Search input -->
    <div v-else class="relative">
      <input
        v-model="query"
        @input="search"
        @focus="showResults = true; peopleDirectory.load().catch(() => {})"
        type="text"
        :placeholder="placeholder"
        class="w-full px-3 py-2 border border-surface-300 rounded-lg text-sm focus:ring-2 focus:ring-brand-500 focus:border-brand-500"
      />

      <p v-if="searching" class="text-xs text-surface-500 mt-1" role="status">{{ $t('Recherche…') }}</p>

      <!-- Results dropdown -->
      <div
        v-if="showResults && (results.length > 0 || canCreate)"
        class="absolute z-10 mt-1 w-full bg-white border rounded-lg shadow-lg max-h-48 overflow-auto"
      >
        <button
          v-for="person in results"
          :key="person.id"
          @click="selectPerson(person)"
          class="w-full text-left px-3 py-2 hover:bg-surface-50 text-sm"
        >
          {{ personLabel(person) }}
          <span v-if="person.birth_date" class="text-surface-400 ml-1">
            ({{ person.birth_date.substring(0, 4) }})
          </span>
          <span v-if="person.elsewhere" class="ml-1 text-xs text-surface-400">· {{ person.elsewhere_label }}</span>
        </button>

        <!-- Création à la volée : quand la personne n'a pas encore de fiche -->
        <button
          v-if="canCreate"
          type="button"
          :disabled="creating"
          @click="createPerson"
          class="w-full text-left px-3 py-2 text-sm font-medium text-brand-600 hover:bg-brand-50 border-t border-surface-100 flex items-center gap-1.5"
        >
          <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" />
          </svg>
          {{ creating ? $t('Création…') : $t('Créer la fiche « :name »', { name: query.trim() }) }}
        </button>
      </div>

      <p v-if="showResults && query.length >= 2 && results.length === 0 && !allowCreate" class="text-xs text-surface-400 mt-1">
        {{ $t('Aucune personne trouvée') }}
      </p>
    </div>
  </div>
</template>

<script setup>
import { ref, computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import axios from 'axios';
import { personLabel } from '@/utils/personName';
import { searchPeople } from '@/utils/personSearch';
import { useToast } from '@/Composables/useToast';
import { usePeopleDirectory } from '@/Composables/usePeopleDirectory';
import { useBringIn } from '@/Composables/useBringIn';
import { t } from '@/i18n';

const props = defineProps({
  label: { type: String, required: true },
  currentPerson: { type: Object, default: null },
  excludeIds: { type: Array, default: () => [] },
  placeholder: { type: String, default: () => t('Rechercher une personne...') },
  // Propose « Créer la fiche » quand la personne cherchée n'existe pas encore.
  allowCreate: { type: Boolean, default: false },
  // Champs pré-remplis à la création (ex. gender: 'M' pour un père).
  createDefaults: { type: Object, default: () => ({}) },
});

const emit = defineEmits(['select', 'remove']);

const toast = useToast();
const peopleDirectory = usePeopleDirectory();
const { confirmBringIn } = useBringIn();

const query = ref('');
const results = ref([]);
const showResults = ref(false);
const creating = ref(false);
const searching = ref(false);

const canCreate = computed(() => props.allowCreate && query.value.trim().length >= 2);

async function createPerson() {
  if (creating.value) return;
  creating.value = true;
  try {
    const { data } = await axios.post('/people', {
      name: query.value.trim(),
      ...props.createDefaults,
    }, { headers: { Accept: 'application/json' } });
    // Annuaire partagé caduc : la nouvelle fiche sera trouvée ensuite.
    peopleDirectory.invalidate();
    selectPerson(data.person);
  } catch (error) {
    toast.error(error.response?.data?.message || t('Impossible de créer la fiche.'));
  } finally {
    creating.value = false;
  }
}

// La liste complète vient de l'annuaire partagé (une requête pour toute la
// page, toutes instances confondues), demandé dès que l'on entre dans le
// champ ; le filtrage est local.
async function search() {
  if (query.value.length < 2) {
    results.value = [];
    searching.value = false;
    return;
  }

  const q = query.value;
  let allPeople;
  searching.value = true;
  try {
    allPeople = await peopleDirectory.load();
  } catch (error) {
    console.error('Erreur chargement personnes:', error);
    allPeople = [];
  }
  // Une frappe plus récente a lancé sa propre recherche.
  if (query.value !== q) return;
  searching.value = false;

  // Insensible aux accents + tolérant aux fautes (helper partagé).
  const candidates = allPeople.filter(p => !props.excludeIds.includes(p.id));
  results.value = searchPeople(q, candidates, p => p.name).slice(0, 8);
}

async function selectPerson(person) {
  // Fiche d'un autre cercle : proposer de l'ajouter au cercle courant.
  if ((await confirmBringIn(person)) === 'cancel') return;
  emit('select', person);
  query.value = '';
  results.value = [];
  showResults.value = false;
}
</script>
