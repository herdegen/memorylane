<template>
  <BaseModal :title="album ? $t('Modifier l\'album') : $t('Créer un album')" @close="$emit('close')">
    <!-- Formulaire -->
    <form @submit.prevent="submit" class="px-6 py-4 space-y-4">
      <FormField
        v-model="form.name"
        id="album-name"
        :label="$t('Nom de l\'album')"
        :placeholder="$t('Ex: Vacances été 2024')"
        :error="form.errors.name"
        required
      />

      <div>
        <label for="album-form-modal-1" class="block text-sm font-medium text-surface-700 mb-2">
          {{ $t('Description') }}
        </label>
        <textarea id="album-form-modal-1"
          v-model="form.description"
          rows="3"
          class="w-full px-4 py-2.5 border border-surface-300 rounded-lg shadow-xs focus:outline-hidden focus:ring-2 focus:ring-brand-500 focus:border-brand-500"
          :placeholder="$t('Décrivez cet album...')"
        ></textarea>
        <p v-if="form.errors.description" class="mt-1 text-sm text-red-600 dark:text-red-400">
          {{ form.errors.description }}
        </p>
      </div>

      <div>
        <label for="album-date" class="block text-sm font-medium text-surface-700 mb-2">
          {{ $t('Date') }} <span class="font-normal text-surface-400">{{ $t('(facultatif)') }}</span>
        </label>
        <input
          id="album-date"
          v-model="form.date"
          type="date"
          class="form-input sm:!w-56"
        />
        <p class="mt-1 text-xs text-surface-500">
          {{ $t('Les photos et vidéos de l\'album sans date la prennent, même celles ajoutées plus tard. Une date de l\'appareil photo ou saisie à la main est gardée.') }}
        </p>
        <p v-if="form.errors.date" class="mt-1 text-sm text-red-600 dark:text-red-400">{{ form.errors.date }}</p>
      </div>

      <!-- Thème : range l'album (filtre, archives à part) -->
      <fieldset>
        <legend class="block text-sm font-medium text-surface-700 mb-2">{{ $t('Thème') }}</legend>
        <div class="flex flex-wrap gap-2">
          <button
            v-for="key in ALBUM_THEMES"
            :key="key"
            type="button"
            class="h-9 px-3 rounded-full text-[13px] font-semibold border transition"
            :class="themeKey(form.theme) === key ? 'bg-action border-action text-white' : 'bg-white border-surface-300 text-surface-600 hover:bg-surface-50'"
            :aria-pressed="themeKey(form.theme) === key"
            @click="form.theme = key === 'moment' ? null : key"
          >
            {{ themeEmoji(key) }} {{ themeLabel(key) }}
          </button>
        </div>
        <p v-if="themeKey(form.theme) === 'archives'" class="mt-1.5 text-xs text-surface-500">
          {{ $t('Des photos de plusieurs époques : l\'album est rangé à part, hors de la frise.') }}
        </p>
        <p v-if="form.errors.theme" class="mt-1 text-sm text-red-600 dark:text-red-400">{{ form.errors.theme }}</p>
      </fieldset>

      <label v-if="!album && circle" class="flex items-start gap-3 rounded-xl border border-surface-200 px-4 py-3 cursor-pointer">
        <input v-model="shareWithCircle" type="checkbox" class="mt-0.5 h-5 w-5 rounded border-surface-300 text-brand-600 focus:ring-brand-500" />
        <span>
          <span class="block text-sm font-medium text-surface-900">{{ $t('Partager avec « :name »', { name: circle.name }) }}</span>
          <span class="block text-sm text-surface-500">{{ $t('Sinon l’album reste privé ; vous pourrez le partager plus tard depuis sa page.') }}</span>
        </span>
      </label>

      <label class="flex items-start gap-3 cursor-pointer">
        <input v-model="form.no_questions" type="checkbox" class="mt-0.5 h-5 w-5 rounded-sm border-surface-300 text-brand-600 focus:ring-brand-500" />
        <span>
          <span class="block text-sm font-medium text-surface-900">{{ $t('Ne pas poser de questions sur ces photos') }}</span>
          <span class="block text-sm text-surface-500">{{ $t('Pour des tableaux, des brochures ou des images trouvées sur internet : la famille ne pourrait pas répondre.') }}</span>
        </span>
      </label>

      <!-- Album intelligent -->
      <div class="border-t border-surface-200 pt-4">
        <div class="flex items-center">
          <input
            id="is-smart"
            v-model="form.is_smart"
            type="checkbox"
            class="h-4 w-4 text-brand-600 focus:ring-brand-500 border-surface-300 rounded-sm"
          />
          <label for="is-smart" class="ml-2 block text-sm text-surface-700">
            {{ $t('Album intelligent (se remplit tout seul selon des critères)') }}
          </label>
        </div>

        <div v-if="form.is_smart" class="mt-4 space-y-3 bg-surface-50 rounded-lg p-4">
          <p class="text-xs text-surface-500">
            {{ $t('L\'album contiendra automatiquement tous les médias correspondant à l\'ensemble des critères choisis — y compris les futurs ajouts.') }}
          </p>

          <!-- Personnes : toutes ensemble sur la photo -->
          <div>
            <label class="form-label" for="smart-person">{{ $t('Personnes') }}</label>
            <div v-if="selectedPeople.length" class="flex flex-wrap gap-1.5 mb-2">
              <span
                v-for="person in selectedPeople"
                :key="person.id"
                class="inline-flex items-center gap-1 pl-2.5 pr-1 py-0.5 rounded-full text-xs font-medium bg-brand-100 text-brand-700"
              >
                {{ person.name }}
                <button
                  type="button"
                  class="w-5 h-5 inline-flex items-center justify-center rounded-full hover:bg-brand-200"
                  :aria-label="$t('Retirer :name', { name: person.name })"
                  @click="removePerson(person.id)"
                >×</button>
              </span>
            </div>
            <select id="smart-person" class="form-select" :value="''" @change="addPerson($event)">
              <option value="">{{ selectedPeople.length ? $t('+ Ajouter une personne (photos où elles sont ensemble)') : $t('— Toutes —') }}</option>
              <option v-for="person in availablePeople" :key="person.id" :value="person.id">
                {{ person.name }}
              </option>
            </select>
          </div>

          <div class="grid grid-cols-2 gap-3">
            <div>
              <label class="form-label" for="smart-tag">{{ $t('Tag') }}</label>
              <select id="smart-tag" v-model="form.smart_rules.tag_id" class="form-select">
                <option :value="null">{{ $t('— Tous —') }}</option>
                <option v-for="tag in tags" :key="tag.id" :value="tag.id">
                  {{ tag.name }}
                </option>
              </select>
            </div>
            <div>
              <label class="form-label" for="smart-type">{{ $t('Type') }}</label>
              <select id="smart-type" v-model="form.smart_rules.type" class="form-select">
                <option :value="null">{{ $t('— Tous —') }}</option>
                <option value="photo">{{ $t('Photos') }}</option>
                <option value="video">{{ $t('Vidéos') }}</option>
                <option value="document">{{ $t('Documents') }}</option>
              </select>
            </div>
          </div>

          <!-- Date : une année précise, ou une période -->
          <div role="group" :aria-label="$t('Date')">
            <div class="flex items-center gap-2 mb-1.5">
              <span class="form-label !mb-0">{{ $t('Date') }}</span>
              <div class="inline-flex rounded-full border border-surface-300 p-0.5 text-xs">
                <button
                  v-for="mode in ['year', 'period']"
                  :key="mode"
                  type="button"
                  class="px-2.5 py-0.5 rounded-full font-medium"
                  :class="dateMode === mode ? 'bg-action text-white' : 'text-surface-600'"
                  :aria-pressed="dateMode === mode"
                  @click="setDateMode(mode)"
                >
                  {{ mode === 'year' ? $t('Une année') : $t('Une période') }}
                </button>
              </div>
            </div>
            <input
              v-if="dateMode === 'year'"
              id="smart-year"
              v-model.number="form.smart_rules.year"
              type="number"
              min="1800"
              max="2200"
              :placeholder="$t('Ex : 2025')"
              :aria-label="$t('Année')"
              class="form-input sm:!w-40"
            />
            <div v-else class="grid grid-cols-2 gap-3">
              <div>
                <label class="text-xs text-surface-500" for="smart-year-from">{{ $t('De (année)') }}</label>
                <input id="smart-year-from" v-model.number="form.smart_rules.year_from" type="number" min="1800" max="2200" :placeholder="$t('Ex : 2010')" class="form-input" />
              </div>
              <div>
                <label class="text-xs text-surface-500" for="smart-year-to">{{ $t('À (année)') }}</label>
                <input id="smart-year-to" v-model.number="form.smart_rules.year_to" type="number" min="1800" max="2200" :placeholder="$t('Ex : 2019')" class="form-input" />
              </div>
            </div>
            <p v-if="form.errors['smart_rules.year_to']" class="mt-1 text-sm text-red-600 dark:text-red-400">
              {{ form.errors['smart_rules.year_to'] }}
            </p>
          </div>

          <p v-if="form.errors.smart_rules" class="text-sm text-red-600 dark:text-red-400">
            {{ form.errors.smart_rules }}
          </p>

          <!-- Aperçu avant d'enregistrer -->
          <div v-if="hasCriteria" class="rounded-lg bg-white border border-surface-200 px-3 py-2 text-sm" aria-live="polite">
            <p v-if="preview.loading && preview.count === null" class="text-surface-500">{{ $t('Calcul…') }}</p>
            <p v-else-if="preview.count !== null" class="font-semibold text-surface-800">
              {{ $tc('Cet album contiendra :count média.|Cet album contiendra :count médias.', preview.count) }}
            </p>
            <p v-if="preview.audience === 'shared'" class="mt-0.5 text-xs text-surface-500">
              {{ $t('L\'album est partagé : seules les photos déjà partagées avec tout son public y entrent.') }}
            </p>
            <p v-else-if="preview.audience === 'frozen'" class="mt-0.5 text-xs text-surface-500">
              {{ $t('L\'album est partagé par un lien ou avec les personnes identifiées : aucune nouvelle photo n\'y entre automatiquement.') }}
            </p>
          </div>

          <!-- Photos retirées à la main : elles ne reviennent pas toutes seules -->
          <div v-if="excludedCount > 0" class="flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-surface-600">
            <span>{{ $tc(':count média retiré à la main ne revient pas automatiquement.|:count médias retirés à la main ne reviennent pas automatiquement.', excludedCount) }}</span>
            <button type="button" class="font-semibold text-brand-700 hover:underline" :disabled="clearingExclusions" @click="clearExclusions">
              {{ $t('Les laisser revenir') }}
            </button>
          </div>
        </div>

        <!-- L'album cesse d'être intelligent : que faire des photos ajoutées automatiquement ? -->
        <fieldset v-if="album?.is_smart && !form.is_smart" class="mt-4 space-y-2 bg-surface-50 rounded-lg p-4">
          <legend class="sr-only">{{ $t('Photos ajoutées automatiquement') }}</legend>
          <label class="flex items-start gap-2 text-sm text-surface-700">
            <input v-model="form.smart_removal" type="radio" value="keep" class="mt-0.5" />
            <span>{{ $t('Garder les photos ajoutées automatiquement (elles deviennent des photos ordinaires de l\'album)') }}</span>
          </label>
          <label class="flex items-start gap-2 text-sm text-surface-700">
            <input v-model="form.smart_removal" type="radio" value="remove" class="mt-0.5" />
            <span>{{ $t('Retirer les photos ajoutées automatiquement (celles ajoutées à la main restent)') }}</span>
          </label>
        </fieldset>
      </div>
    </form>

    <!-- Pied de page -->
    <template #footer>
      <button type="button" class="btn-secondary" @click="$emit('close')">
        {{ $t('Annuler') }}
      </button>
      <FormButton
        type="submit"
        :text="album ? $t('Enregistrer') : $t('Créer')"
        :loading-text="album ? $t('Enregistrement...') : $t('Création...')"
        :loading="form.processing"
        @click="submit"
      />
    </template>
  </BaseModal>
</template>

<script setup>
import { ref, computed, watch, onMounted, onBeforeUnmount } from 'vue';
import axios from 'axios';
import { useForm } from '@inertiajs/vue3';
import BaseModal from '@/Components/BaseModal.vue';
import FormField from '@/Components/Forms/FormField.vue';
import FormButton from '@/Components/Forms/FormButton.vue';
import { usePeopleDirectory } from '@/Composables/usePeopleDirectory';
import { useTags } from '@/Composables/useTags';
import { useCircle } from '@/Composables/useCircle';
import { useToast } from '@/Composables/useToast';
import { ALBUM_THEMES, themeKey, themeEmoji, themeLabel } from '@/utils/albumThemes';
import { t } from '@/i18n';

const props = defineProps({
  album: {
    type: Object,
    default: null,
  },
});

const emit = defineEmits(['close', 'saved']);
const { current: circle } = useCircle();
// Coché d'office : un album oublié en privé reste
// introuvable pour les autres. La case est visible, on peut la décocher.
const shareWithCircle = ref(true);

const toast = useToast();
const people = ref([]);
const tags = ref([]);

const rules = props.album?.smart_rules || {};
// Plusieurs personnes (person_ids) ; l'ancien format n'en avait qu'une (person_id).
const initialPeople = [...new Set([...(rules.person_ids || []), rules.person_id].filter(Boolean))];

const form = useForm({
  name: props.album?.name || '',
  description: props.album?.description || '',
  date: props.album?.date ? String(props.album.date).slice(0, 10) : '',
  theme: props.album?.theme || null,
  cover_media_id: props.album?.cover_media_id || null,
  is_smart: props.album?.is_smart || false,
  no_questions: Boolean(props.album?.no_questions),
  smart_rules: {
    person_ids: initialPeople,
    tag_id: rules.tag_id || null,
    year: rules.year || null,
    year_from: rules.year_from || null,
    year_to: rules.year_to || null,
    type: rules.type || null,
  },
  // L'album cesse d'être intelligent : garder (défaut) ou retirer les photos ajoutées automatiquement.
  smart_removal: 'keep',
});

// ---- Personnes ---------------------------------------------------------------
const peopleById = computed(() => Object.fromEntries(people.value.map((p) => [p.id, p])));
const selectedPeople = computed(() => form.smart_rules.person_ids
  .map((id) => peopleById.value[id] || { id, name: '…' }));
const availablePeople = computed(() => people.value.filter((p) => !form.smart_rules.person_ids.includes(p.id)));
const addPerson = (event) => {
  const id = event.target.value;
  if (id && !form.smart_rules.person_ids.includes(id)) form.smart_rules.person_ids.push(id);
  event.target.value = '';
};
const removePerson = (id) => {
  form.smart_rules.person_ids = form.smart_rules.person_ids.filter((p) => p !== id);
};

// ---- Date : une année ou une période ---------------------------------------
const dateMode = ref(rules.year_from || rules.year_to ? 'period' : 'year');
const setDateMode = (mode) => {
  dateMode.value = mode;
  if (mode === 'year') {
    form.smart_rules.year_from = null;
    form.smart_rules.year_to = null;
  } else {
    form.smart_rules.year = null;
  }
};

// Critères réellement remplis (l'input number renvoie '' quand on l'efface).
const filled = (v) => v !== null && v !== undefined && v !== '';
const cleanRules = () => {
  const r = form.smart_rules;
  const out = {};
  if (r.person_ids.length) out.person_ids = [...r.person_ids];
  for (const key of ['tag_id', 'year', 'year_from', 'year_to', 'type']) {
    if (filled(r[key])) out[key] = r[key];
  }
  return out;
};
const hasCriteria = computed(() => Object.keys(cleanRules()).length > 0);

// ---- Aperçu : combien de médias contiendrait l'album -----------------------
const preview = ref({ count: null, audience: null, loading: false });
let previewTimer = null;
let previewSeq = 0;
const loadPreview = async () => {
  const seq = ++previewSeq;
  const params = {};
  if (props.album?.id) params.album_id = props.album.id;
  for (const [key, value] of Object.entries(cleanRules())) {
    if (Array.isArray(value)) value.forEach((v, i) => { params[`smart_rules[${key}][${i}]`] = v; });
    else params[`smart_rules[${key}]`] = value;
  }
  preview.value.loading = true;
  try {
    const { data } = await axios.get('/albums/smart-preview', { params, headers: { Accept: 'application/json' } });
    if (seq === previewSeq) preview.value = { count: data.count, audience: data.audience, loading: false };
  } catch {
    // Critères encore invalides (période à l'envers…) : pas d'aperçu.
    if (seq === previewSeq) preview.value = { count: null, audience: null, loading: false };
  }
};
watch(
  () => [form.is_smart, JSON.stringify(cleanRules())],
  () => {
    clearTimeout(previewTimer);
    if (!form.is_smart || !hasCriteria.value) {
      preview.value = { count: null, audience: null, loading: false };
      return;
    }
    form.clearErrors('smart_rules');
    previewTimer = setTimeout(loadPreview, 350);
  },
  { immediate: true },
);
onBeforeUnmount(() => clearTimeout(previewTimer));

// ---- Photos retirées à la main ------------------------------------------------
const excludedCount = ref(props.album?.smart_excluded_count || 0);
const clearingExclusions = ref(false);
const clearExclusions = async () => {
  clearingExclusions.value = true;
  try {
    const { data } = await axios.delete(`/albums/${props.album.id}/smart-exclusions`, { headers: { Accept: 'application/json' } });
    excludedCount.value = 0;
    toast.success(data.message);
    loadPreview();
    emit('saved');
  } catch (error) {
    toast.error(error.response?.data?.message || t('Impossible de laisser revenir ces médias.'));
  } finally {
    clearingExclusions.value = false;
  }
};

const peopleDirectory = usePeopleDirectory();
const tagList = useTags();

// Les listes ne sont chargées que si la section intelligente est utilisée
// (annuaire et tags partagés : souvent déjà en cache).
let listsLoaded = false;
const loadLists = async () => {
  if (listsLoaded) return;
  listsLoaded = true;
  try {
    [people.value, tags.value] = await Promise.all([peopleDirectory.load(), tagList.load()]);
  } catch (error) {
    console.error('Impossible de charger personnes/tags :', error);
  }
};

watch(() => form.is_smart, (isSmart) => {
  if (isSmart) loadLists();
});

onMounted(() => {
  if (form.is_smart) loadLists();
});

const submit = () => {
  if (!form.date) form.date = null;

  // Un album intelligent sans critère prendrait TOUTES les photos.
  if (form.is_smart && !hasCriteria.value) {
    form.setError('smart_rules', t('Choisissez au moins un critère : une personne, un tag, une année, une période ou un type.'));
    return;
  }

  const options = {
    onSuccess: () => {
      emit('saved');
      emit('close');
    },
  };

  form.transform((data) => ({
    ...data,
    smart_rules: data.is_smart ? cleanRules() : null,
    share_household_id: !props.album && shareWithCircle.value ? circle.value?.id : undefined,
    smart_removal: props.album?.is_smart && !data.is_smart ? data.smart_removal : undefined,
  }));

  if (props.album) {
    form.put(`/albums/${props.album.id}`, options);
  } else {
    form.post('/albums', options);
  }
};
</script>
