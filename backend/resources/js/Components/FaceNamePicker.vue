<template>
  <!-- Nommer UN visage : ressemblances d'abord, puis la recherche dans ses
       cercles, ou une nouvelle fiche. Émet `done` avec la personne (null :
       « inconnu »). Même journal que le jeu « Qui est-ce ? ». -->
  <BottomSheet :open="!!face" :title="$t('Qui est-ce ?')" @close="$emit('close')">
    <div v-if="face" class="flex items-center gap-3 mb-3">
      <img :src="`/vision/faces/${face.id}/crop`" alt="" class="w-20 h-20 object-cover rounded-sm bg-surface-200" />
      <input v-model="query" type="search" class="form-input flex-1 min-w-0 h-12 text-base" :placeholder="$t('Prénom, nom…')" :aria-label="$t('Chercher une personne')" autocomplete="off" />
    </div>
    <p v-if="loading" class="text-sm text-surface-500">{{ $t('Recherche…') }}</p>
    <div class="-mx-4 divide-y divide-surface-100 max-h-[42vh] overflow-y-auto">
      <button v-for="p in results" :key="p.id" type="button" class="w-full flex items-center gap-3 px-4 min-h-14 text-left hover:bg-surface-50 disabled:opacity-50" :disabled="busy" @click="name(p)">
        <PersonAvatar :person="p" :size="10" class="shrink-0" />
        <span class="min-w-0">
          <span class="block text-base font-semibold text-surface-900 truncate">{{ p.name }}</span>
          <span v-if="lifeYears(p)" class="block text-sm text-surface-500 tabular-nums">{{ lifeYears(p) }}</span>
        </span>
      </button>
    </div>
    <button v-if="query.trim().length >= 2" type="button" class="btn-secondary w-full mt-3" :disabled="busy" @click="create">{{ $t('Créer la fiche « :name »', { name: query.trim() }) }}</button>
    <!-- « Je ne sais pas » ne vaut que pour soi ; l'autre retire le visage pour tout le cercle. -->
    <div class="mt-3 grid grid-cols-2 gap-2">
      <button type="button" class="btn-secondary" :disabled="busy" @click="dontKnow">{{ $t('Je ne sais pas') }}</button>
      <button type="button" class="btn-secondary" :disabled="busy" @click="stranger">{{ isFriends ? $t('Pas du groupe') : $t('Pas de la famille') }}</button>
    </div>
  </BottomSheet>
  <PhotoDateFix :refusal="refusal" @close="refusal = null" @fixed="onDateFixed" />
</template>

<script setup>
import { computed, ref, watch } from 'vue';
import axios from 'axios';
import BottomSheet from '@/Components/BottomSheet.vue';
import PersonAvatar from '@/Components/PersonAvatar.vue';
import PhotoDateFix from '@/Components/PhotoDateFix.vue';
import { usePeopleDirectory } from '@/Composables/usePeopleDirectory';
import { useCircle } from '@/Composables/useCircle';
import { useToast } from '@/Composables/useToast';
import { apiError } from '@/utils/apiError';
import { lifeYears, rankForFace } from '@/utils/faceCandidates';
import { t } from '@/i18n';

const props = defineProps({ face: { type: Object, default: null } });
const emit = defineEmits(['close', 'done', 'date-fixed']);
const toast = useToast();
const directory = usePeopleDirectory();
const { isFriends } = useCircle();

const query = ref('');
const people = ref([]);
const suggestions = ref([]);
const photo = ref(null);
const loading = ref(false);
const busy = ref(false);

watch(() => props.face?.id, async (id) => {
  query.value = '';
  suggestions.value = [];
  photo.value = null;
  if (!id) return;
  loading.value = true;
  try {
    const [list, { data }] = await Promise.all([directory.load(), axios.get(`/vision/faces/${id}/suggest`)]);
    if (props.face?.id !== id) return;
    people.value = list.filter((p) => !p.elsewhere);
    suggestions.value = [...data.suggestions.map((s) => s.person), ...(data.album_people || [])];
    photo.value = data.photo;
  } catch (e) {
    toast.error(apiError(e, t('Impossible de charger la liste.')));
  } finally {
    loading.value = false;
  }
});

const results = computed(() => {
  if (query.value.trim()) return rankForFace(people.value, query.value, photo.value).slice(0, 20);
  const seen = new Set();
  return [...suggestions.value, ...rankForFace(people.value, '', photo.value)].filter((p) => !seen.has(p.id) && seen.add(p.id)).slice(0, 12);
});

const answer = async (kind, payload, person) => {
  if (busy.value || !props.face) return;
  busy.value = true;
  try {
    await axios.post('/quests/answer', { question_type: 'face_identify', subject_id: props.face.id, answer_kind: kind, payload });
    emit('done', person);
  } catch (e) {
    if (e.response?.status === 422 && e.response.data?.code === 'photo_date') {
      refusal.value = e.response.data;
      retry = () => answer(kind, payload, person);
    } else if (e.response?.status === 409) {
      toast.info(t('Déjà identifié par quelqu’un'));
      emit('done', null);
    } else {
      toast.error(apiError(e, t('Réponse non enregistrée.')));
    }
  } finally {
    busy.value = false;
  }
};
const name = (p) => answer('answered', { person_id: p.id }, p);
const dontKnow = () => answer('dont_know', null, null);
const stranger = () => answer('no', { reason: 'stranger' }, null);
const create = async () => {
  if (busy.value) return;
  busy.value = true;
  let person = null;
  try {
    person = (await axios.post('/people', { name: query.value.trim() }, { headers: { Accept: 'application/json' } })).data.person;
  } catch (e) {
    toast.error(apiError(e, t('Impossible de créer la fiche.')));
  } finally {
    busy.value = false;
  }
  if (person) name(person);
};

// Date de la photo incompatible avec la personne : la corriger, puis réessayer.
const refusal = ref(null);
let retry = null;
const onDateFixed = (fix) => {
  refusal.value = null;
  emit('date-fixed', fix);
  retry?.();
  retry = null;
};
</script>
