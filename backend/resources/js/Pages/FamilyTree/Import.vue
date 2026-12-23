<template>
  <Head :title="$t('Import GEDCOM')" />
  <AppLayout :title="$t('Import GEDCOM')">
    <div class="py-6 sm:py-12">
      <div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8">
        <Link
          href="/family-tree"
          class="inline-flex items-center text-sm text-surface-500 hover:text-surface-700 mb-6"
        >
          &larr; {{ $t("Retour à l'arbre") }}
        </Link>

        <h1 class="text-display text-4xl text-surface-900 mb-6">{{ $t('Importer un fichier GEDCOM') }}</h1>

        <!-- Step 1: Upload -->
        <div v-if="step === 'upload'" class="bg-white rounded-lg shadow-md p-6">
          <p class="text-surface-600 mb-4">
            {{ $t('Sélectionnez un fichier GEDCOM (.ged) exporté depuis Geneanet ou un autre logiciel de généalogie.') }}
          </p>

          <div
            class="border-2 border-dashed border-surface-300 rounded-lg p-8 text-center"
            :class="{ 'border-brand-400 bg-brand-50': isDragging }"
            @dragover.prevent="isDragging = true"
            @dragleave="isDragging = false"
            @drop.prevent="handleDrop"
          >
            <input
              ref="fileInput"
              type="file"
              accept=".ged,.gedcom"
              class="hidden"
              @change="handleFileSelect"
            />
            <svg class="mx-auto h-12 w-12 text-surface-400 mb-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 16a4 4 0 01-.88-7.903A5 5 0 1115.9 6L16 6a5 5 0 011 9.9M15 13l-3-3m0 0l-3 3m3-3v12" />
            </svg>
            <button
              @click="$refs.fileInput.click()"
              class="px-6 py-3 bg-brand-600 text-white rounded-lg hover:bg-brand-700 disabled:opacity-50"
              :disabled="uploading"
            >
              {{ uploading ? $t('Analyse en cours...') : $t('Choisir un fichier') }}
            </button>
            <p class="mt-2 text-sm text-surface-500">{{ $t('ou glissez-déposez un fichier .ged ici') }}</p>
          </div>

          <p v-if="uploadError" class="mt-4 text-red-600 dark:text-red-400 text-sm">{{ uploadError }}</p>

          <!-- Previous imports -->
          <div v-if="imports.length > 0" class="mt-8">
            <h3 class="font-semibold text-surface-900 mb-3">{{ $t('Imports précédents') }}</h3>
            <div v-for="imp in imports" :key="imp.id" class="flex items-center justify-between py-2 border-b">
              <div>
                <span class="font-medium">{{ imp.filename }}</span>
                <span class="text-sm text-surface-500 ml-2">{{ $tc(':count individu|:count individus', imp.individuals_count) }}</span>
              </div>
              <span
                :class="{
                  'text-green-600 dark:text-green-400': imp.status === 'completed',
                  'text-yellow-600 dark:text-yellow-400': imp.status === 'matching',
                  'text-red-600 dark:text-red-400': imp.status === 'failed',
                  'text-surface-500': imp.status === 'pending',
                }"
                class="text-sm font-medium"
              >
                {{ statusLabel(imp.status) }}
              </span>
            </div>
          </div>
        </div>

        <!-- Step 2: Match review -->
        <div v-if="step === 'matching'" class="bg-white rounded-lg shadow-md p-6">
          <div class="flex justify-between items-center mb-6">
            <div>
              <h2 class="text-lg font-semibold">{{ $t('Vérification des correspondances') }}</h2>
              <p class="text-sm text-surface-500">
                {{ $tc(':count individu trouvé dans le fichier.|:count individus trouvés dans le fichier.', suggestions.length) }}
                {{ $t('Choisissez de créer, associer ou ignorer chaque personne.') }}
              </p>
            </div>
            <div class="flex gap-2">
              <button
                @click="setAllDecisions('create')"
                class="px-3 py-1 text-sm bg-green-100 dark:bg-green-500/15 text-green-700 dark:text-green-300 rounded-sm hover:bg-green-200 dark:hover:bg-green-500/25"
              >
                {{ $t('Tout créer') }}
              </button>
              <button
                @click="setAllDecisions('skip')"
                class="px-3 py-1 text-sm bg-surface-100 text-surface-700 rounded-sm hover:bg-surface-200"
              >
                {{ $t('Tout ignorer') }}
              </button>
            </div>
          </div>

          <div class="space-y-3 max-h-[60vh] overflow-y-auto">
            <div
              v-for="suggestion in suggestions"
              :key="suggestion.gedcom_id"
              class="border rounded-lg p-4"
              :class="{
                'border-teal-300 dark:border-teal-500/40 bg-teal-50 dark:bg-teal-500/10': decisions[suggestion.gedcom_id] === 'create',
                'border-brand-300 bg-brand-50': decisions[suggestion.gedcom_id]?.startsWith('match_'),
                'border-surface-200 bg-surface-50': decisions[suggestion.gedcom_id] === 'skip',
              }"
            >
              <div class="flex items-center justify-between">
                <div>
                  <span class="font-medium">{{ suggestion.name }}</span>
                  <span v-if="suggestion.birth_date" class="text-sm text-surface-500 ml-2">
                    {{ suggestion.birth_date }}
                  </span>
                  <span v-if="suggestion.death_date" class="text-sm text-surface-500">
                    - {{ suggestion.death_date }}
                  </span>
                  <span class="text-xs text-surface-400 ml-2">
                    {{ suggestion.sex === 'M' ? $t('Homme') : suggestion.sex === 'F' ? $t('Femme') : '' }}
                  </span>
                </div>

                <div class="flex gap-2">
                  <button
                    @click="decisions[suggestion.gedcom_id] = 'create'"
                    :class="decisions[suggestion.gedcom_id] === 'create' ? 'bg-teal-600 text-white' : 'bg-surface-100 text-surface-700'"
                    class="px-3 py-1 text-sm rounded-lg"
                  >
                    {{ $t('Créer') }}
                  </button>
                  <button
                    @click="decisions[suggestion.gedcom_id] = 'skip'"
                    :class="decisions[suggestion.gedcom_id] === 'skip' ? 'bg-surface-600 text-white' : 'bg-surface-100 text-surface-700'"
                    class="px-3 py-1 text-sm rounded-lg"
                  >
                    {{ $t('Ignorer') }}
                  </button>
                </div>
              </div>

              <div v-if="suggestion.matches.length > 0" class="mt-3">
                <p class="text-xs text-surface-500 mb-1">{{ $t('Correspondances possibles :') }}</p>
                <div class="flex flex-wrap gap-2">
                  <button
                    v-for="match in suggestion.matches"
                    :key="match.person_id"
                    @click="decisions[suggestion.gedcom_id] = 'match_' + match.person_id"
                    :class="decisions[suggestion.gedcom_id] === 'match_' + match.person_id ? 'bg-brand-600 text-white' : 'bg-brand-50 text-brand-700'"
                    class="px-3 py-1 text-sm rounded-lg border border-brand-200"
                  >
                    {{ match.person_name }}
                    <span class="text-xs opacity-75">({{ match.score }}%)</span>
                  </button>
                </div>
              </div>
            </div>
          </div>

          <div class="mt-6 flex justify-end gap-3">
            <button
              @click="step = 'upload'"
              class="px-4 py-2 text-sm text-surface-700 bg-white border border-surface-300 rounded-lg hover:bg-surface-50"
            >
              {{ $t('Annuler') }}
            </button>
            <button
              @click="confirmImport"
              :disabled="importing"
              class="px-6 py-2 text-sm text-white bg-brand-600 rounded-lg hover:bg-brand-700 disabled:opacity-50"
            >
              {{ importing ? $t('Import en cours...') : $t('Confirmer l\'import') }}
            </button>
          </div>
        </div>

        <!-- Step 3: Results -->
        <div v-if="step === 'results'" class="bg-white rounded-lg shadow-md p-6 text-center">
          <svg class="mx-auto h-16 w-16 text-green-500 mb-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
          </svg>
          <h2 class="text-xl font-semibold text-surface-900 mb-2">{{ $t('Import terminé') }}</h2>
          <div class="text-surface-600 space-y-1">
            <p>{{ $tc(':count personne créée|:count personnes créées', importStats.created) }}</p>
            <p>{{ $tc(':count personne associée|:count personnes associées', importStats.matched) }}</p>
            <p>{{ $tc(':count personne ignorée|:count personnes ignorées', importStats.skipped) }}</p>
          </div>
          <Link
            href="/family-tree"
            class="mt-6 inline-flex items-center px-6 py-2 text-sm text-white bg-brand-600 rounded-lg hover:bg-brand-700"
          >
            {{ $t("Voir l'arbre généalogique") }}
          </Link>
        </div>
      </div>
    </div>
  </AppLayout>
</template>

<script setup>
import { ref, reactive } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import axios from 'axios';
import { useToast } from '@/Composables/useToast';
import { usePeopleDirectory } from '@/Composables/usePeopleDirectory';
import { t } from '@/i18n';

const toast = useToast();

const props = defineProps({
  imports: { type: Array, default: () => [] },
});

const step = ref('upload');
const uploading = ref(false);
const importing = ref(false);
const uploadError = ref('');
const isDragging = ref(false);
const importId = ref(null);
const suggestions = ref([]);
const decisions = reactive({});
const importStats = ref({ created: 0, matched: 0, skipped: 0 });

function handleFileSelect(e) {
  const file = e.target.files[0];
  if (file) uploadFile(file);
}

function handleDrop(e) {
  isDragging.value = false;
  const file = e.dataTransfer.files[0];
  if (file) uploadFile(file);
}

async function uploadFile(file) {
  uploading.value = true;
  uploadError.value = '';

  const formData = new FormData();
  formData.append('file', file);

  try {
    const response = await axios.post('/family-tree/import/upload', formData, {
      headers: { 'Content-Type': 'multipart/form-data' },
    });

    importId.value = response.data.import_id;
    suggestions.value = response.data.suggestions;

    // Default decisions: auto-match high-confidence, otherwise create
    suggestions.value.forEach(s => {
      if (s.matches.length > 0 && s.matches[0].score >= 80) {
        decisions[s.gedcom_id] = 'match_' + s.matches[0].person_id;
      } else {
        decisions[s.gedcom_id] = 'create';
      }
    });

    step.value = 'matching';
  } catch (error) {
    uploadError.value = error.response?.data?.message || t('Erreur lors de l\'analyse du fichier');
  } finally {
    uploading.value = false;
  }
}

async function confirmImport() {
  importing.value = true;
  try {
    const response = await axios.post(`/family-tree/import/${importId.value}/confirm`, {
      decisions: { ...decisions },
    });
    importStats.value = response.data.stats;
    // Fiches créées/fusionnées par l'import : annuaire partagé caduc.
    usePeopleDirectory().invalidate();
    step.value = 'results';
  } catch (error) {
    toast.error(error.response?.data?.message || t("Erreur lors de l'import."));
  } finally {
    importing.value = false;
  }
}

function setAllDecisions(action) {
  suggestions.value.forEach(s => {
    decisions[s.gedcom_id] = action;
  });
}

function statusLabel(status) {
  const labels = {
    pending: t('En attente'),
    matching: t('En cours de vérification'),
    importing: t('Import en cours'),
    completed: t('Terminé'),
    failed: t('Échoué'),
  };
  return labels[status] || status;
}
</script>
