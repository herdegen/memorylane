<template>
  <!-- « Compléter l'album » : les photos une par une, en grand. Pour un proche
       à qui on a demandé de l'aide (mail), parfois peu à l'aise : un écran, une
       photo, trois gestes — nommer, dater, raconter. Tout s'enregistre au fur
       et à mesure. -->
  <Head :title="$t('Compléter l’album')" />
  <AppLayout>
    <div class="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8 py-5 sm:py-8">
      <Link :href="`/albums/${album.id}`" class="inline-flex items-center min-h-10 text-sm text-surface-600 hover:text-surface-900">← {{ $t('Voir tout l’album') }}</Link>
      <h1 class="font-display text-2xl sm:text-3xl font-semibold text-surface-900">{{ album.name }}</h1>

      <div v-if="ask && !index" class="mt-3 border-l-2 border-brand-500 pl-4 max-w-2xl">
        <p v-if="ask.message" class="font-hand text-xl text-surface-900 whitespace-pre-line">{{ ask.message }}</p>
        <p class="text-sm text-surface-600">{{ ask.by ? $t(':name vous demande un coup de main.', { name: ask.by }) : $t('Un proche vous demande un coup de main.') }}</p>
      </div>

      <template v-if="photo">
        <div class="mt-4 flex items-center gap-3 text-sm text-surface-600">
          <span class="tabular-nums shrink-0">{{ $t('Photo :n sur :total', { n: index + 1, total: photos.length }) }}</span>
          <span class="flex-1 h-1 bg-surface-200"><span class="block h-full bg-brand-500 transition-all" :style="{ width: `${((index + 1) / photos.length) * 100}%` }"></span></span>
        </div>

        <div class="mt-4 grid gap-6 lg:grid-cols-[minmax(0,1fr)_22rem] items-start">
          <div ref="photoEl" class="flex justify-center bg-surface-100 scroll-mt-20">
            <div class="relative">
              <img :key="photo.id" :src="photo.url" :alt="photo.title || $t('Photo de l’album')" class="block max-w-full max-h-[58vh] lg:max-h-[72vh] w-auto" />
              <button
                v-for="(f, i) in open"
                :key="f.id"
                type="button"
                class="absolute border-2 border-amber-300 shadow-[0_0_0_1px_rgba(0,0,0,.55)] hover:bg-amber-300/20"
                :style="{ left: `${f.box.x}%`, top: `${f.box.y}%`, width: `${f.box.width}%`, height: `${f.box.height}%` }"
                :aria-label="$t('Visage :n : qui est-ce ?', { n: i + 1 })"
                @click="naming = f"
              >
                <span class="absolute -top-3 -left-3 w-6 h-6 rounded-full bg-amber-300 text-black text-[13px] font-bold leading-6">{{ i + 1 }}</span>
              </button>
            </div>
          </div>

          <div class="space-y-6">
            <section v-if="open.length">
              <h2 class="text-lg font-semibold text-surface-900">{{ $tc('Qui est cette personne ?|Qui sont ces personnes ?', open.length) }}</h2>
              <div class="mt-2 flex flex-wrap gap-3">
                <button v-for="(f, i) in open" :key="f.id" type="button" class="w-[5.5rem] text-center" @click="naming = f">
                  <span class="relative block">
                    <img :src="`/vision/faces/${f.id}/crop`" alt="" loading="lazy" class="w-[5.5rem] h-[5.5rem] object-cover rounded-sm bg-surface-200" />
                    <span class="absolute top-1 left-1 w-6 h-6 rounded-full bg-amber-300 text-black text-[13px] font-bold leading-6">{{ i + 1 }}</span>
                  </span>
                  <span class="mt-1 inline-flex items-center min-h-8 text-sm font-semibold text-brand-700 underline underline-offset-2">{{ $t('Nommer') }}</span>
                </button>
              </div>
            </section>
            <p v-if="photo.people.length" class="text-[15px] text-surface-700">
              <span class="text-surface-500">{{ $t('Sur la photo :') }}</span> {{ photo.people.map((p) => p.name).join(', ') }}
            </p>

            <section>
              <h2 class="text-lg font-semibold text-surface-900">{{ $t('Quand était-ce ?') }}</h2>
              <p v-if="!dating" class="mt-1 flex flex-wrap items-center gap-x-3 text-[15px] text-surface-700">
                <span>{{ dateLabel || $t('Date inconnue') }}</span>
                <button type="button" class="min-h-10 font-semibold text-brand-700 underline underline-offset-2" @click="startDating">{{ dateLabel ? $t('Corriger') : $t('Je sais') }}</button>
              </p>
              <div v-else class="mt-2 space-y-3">
                <PhotoDateInput v-model="date" />
                <div class="flex gap-2">
                  <button type="button" class="btn-primary" :disabled="!date.date || savingDate" @click="saveDate">{{ $t('Enregistrer') }}</button>
                  <button type="button" class="btn-ghost" @click="dating = false">{{ $t('Annuler') }}</button>
                </div>
              </div>
            </section>

            <VoiceNotesPanel :key="photo.id" ref="notes" :media-id="photo.id" :initial-notes="photo.notes" @change="photo.notes = $event" />
          </div>
        </div>

        <div class="sticky bottom-0 max-lg:bottom-[calc(4rem+env(safe-area-inset-bottom))] z-20 mt-8 -mx-4 px-4 py-3 bg-page border-t border-surface-300 flex items-center justify-between gap-3">
          <button type="button" class="btn-secondary min-h-12" :disabled="!index" @click="go(-1)">← {{ $t('Précédente') }}</button>
          <button type="button" class="btn-primary min-h-12 px-6" @click="go(1)">{{ index + 1 < photos.length ? $t('Photo suivante') : $t('Terminer') }} →</button>
        </div>
      </template>

      <div v-else class="mt-10 max-w-xl">
        <h2 class="font-display text-2xl font-semibold text-surface-900">{{ photos.length ? $t('Merci !') : $t('Pas encore de photo ici') }}</h2>
        <p v-if="photos.length" class="mt-2 text-surface-700">{{ summary }}</p>
        <div class="mt-5 flex flex-wrap gap-3">
          <Link :href="`/albums/${album.id}`" class="btn-primary">{{ $t('Voir tout l’album') }}</Link>
          <button v-if="photos.length" type="button" class="btn-secondary" @click="index = 0">{{ $t('Reprendre au début') }}</button>
        </div>
      </div>
    </div>

    <FaceNamePicker :face="naming" @close="naming = null" @done="onNamed" @date-fixed="onDateFixed" />
  </AppLayout>
</template>

<script setup>
import { computed, nextTick, ref } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import axios from 'axios';
import AppLayout from '@/Layouts/AppLayout.vue';
import FaceNamePicker from '@/Components/FaceNamePicker.vue';
import PhotoDateInput from '@/Components/PhotoDateInput.vue';
import VoiceNotesPanel from '@/Components/VoiceNotesPanel.vue';
import { useToast } from '@/Composables/useToast';
import { apiError } from '@/utils/apiError';
import { formatMediaDate } from '@/utils/format';
import { t, tc } from '@/i18n';

const props = defineProps({
  album: { type: Object, required: true },
  // { by, message } : la demande reçue, s'il y en a une
  ask: { type: Object, default: null },
  // [{ id, url, title, taken_at, taken_at_precision, people, faces: [{ id, box }], notes }]
  photos: { type: Array, default: () => [] },
});
const toast = useToast();

const photos = ref(props.photos.map((p) => ({ ...p })));
const index = ref(0);
const photo = computed(() => photos.value[index.value] || null);
const open = computed(() => photo.value?.faces || []);
const photoEl = ref(null);
const notes = ref(null);

// ---- Visages ---------------------------------------------------------------
const naming = ref(null);
const named = ref(0);
const onNamed = (person) => {
  const p = photo.value;
  p.faces = p.faces.filter((f) => f.id !== naming.value.id);
  if (person) {
    named.value++;
    if (!p.people.some((x) => x.id === person.id)) p.people = [...p.people, { id: person.id, name: person.name }];
    toast.success(t('Merci, c’est noté : :name', { name: person.name }));
  }
  naming.value = null;
};
const onDateFixed = ({ year, precision }) => {
  photo.value.taken_at = `${year}-01-01T12:00`;
  photo.value.taken_at_precision = precision;
};

// ---- Date --------------------------------------------------------------------
const dating = ref(false);
const date = ref({ date: null, precision: 'year' });
const savingDate = ref(false);
const dateLabel = computed(() => (photo.value ? formatMediaDate(photo.value) : ''));
const startDating = () => {
  // On se souvient rarement du jour : l'année d'abord.
  date.value = { date: photo.value.taken_at, precision: photo.value.taken_at ? photo.value.taken_at_precision : 'year' };
  dating.value = true;
};
const saveDate = async () => {
  savingDate.value = true;
  try {
    await axios.put(`/media/${photo.value.id}`, { taken_at: date.value.date, taken_at_precision: date.value.precision }, { headers: { Accept: 'application/json' } });
    photo.value.taken_at = date.value.date;
    photo.value.taken_at_precision = date.value.precision;
    dating.value = false;
    toast.success(t('Date enregistrée.'));
  } catch (e) {
    toast.error(apiError(e, t('La date n’a pas pu être enregistrée.')));
  } finally {
    savingDate.value = false;
  }
};

// ---- D'une photo à l'autre ---------------------------------------------------
const go = async (step) => {
  // Un souvenir écrit mais pas envoyé part avec la photo ; s'il échoue, on reste.
  if (notes.value && !(await notes.value.saveDraft())) return;
  dating.value = false;
  index.value = Math.min(photos.value.length, Math.max(0, index.value + step));
  await nextTick();
  (photoEl.value || document.body).scrollIntoView({ block: 'start' });
};

const told = computed(() => photos.value.reduce((n, p, i) => n + p.notes.length - props.photos[i].notes.length, 0));
const summary = computed(() => [
  named.value ? tc('Vous avez nommé :count visage.|Vous avez nommé :count visages.', named.value) : null,
  told.value > 0 ? tc('Vous avez raconté :count souvenir.|Vous avez raconté :count souvenirs.', told.value) : null,
  t('Vous pouvez revenir quand vous voulez : tout est enregistré.'),
].filter(Boolean).join(' '));
</script>
