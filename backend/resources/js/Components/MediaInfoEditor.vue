<template>
  <div ref="root" class="bg-white rounded-xl border border-surface-200 shadow-xs p-4 sm:p-6">
    <!-- Téléphone : section repliée par défaut (titre = bouton pour déplier) -->
    <div class="flex items-center justify-between" :class="expanded ? 'mb-4' : 'sm:mb-4'">
      <button
        type="button"
        data-guide="media-info"
        class="flex items-center gap-2 text-left sm:pointer-events-none"
        :aria-expanded="expanded"
        @click="open = !open"
      >
        <h2 class="text-lg font-semibold text-surface-900">{{ $t('Informations') }}</h2>
        <svg class="sm:hidden w-5 h-5 text-surface-400 transition-transform" :class="expanded ? 'rotate-180' : ''" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 9l6 6 6-6" /></svg>
      </button>
      <button
        v-if="!isEditing && canEdit"
        data-guide="media-edit"
        @click="startEditing"
        class="text-sm text-brand-600 hover:text-brand-800"
        :class="expanded ? '' : 'hidden sm:inline'"
      >
        {{ $t('Modifier') }}
      </button>
    </div>
    <div :class="expanded ? '' : 'hidden sm:block'">

    <!-- Edit Mode -->
    <form v-if="isEditing" @submit.prevent="save" class="space-y-4">
      <div>
        <label for="title" class="block text-sm font-medium text-surface-700 mb-1">
          {{ $t('Titre') }}
        </label>
        <input
          id="title"
          v-model="form.title"
          type="text"
          class="w-full px-3 py-2 border border-surface-300 rounded-lg focus:outline-hidden focus:ring-2 focus:ring-brand-500 focus:border-brand-500"
          :placeholder="$t('Titre du média')"
        />
      </div>

      <div>
        <label for="description" class="block text-sm font-medium text-surface-700 mb-1">
          {{ $t('Description') }}
        </label>
        <textarea
          id="description"
          v-model="form.description"
          rows="3"
          class="w-full px-3 py-2 border border-surface-300 rounded-lg focus:outline-hidden focus:ring-2 focus:ring-brand-500 focus:border-brand-500"
          :placeholder="$t('Décrivez ce média...')"
        ></textarea>
      </div>

      <div>
        <label for="taken_at" class="block text-sm font-medium text-surface-700 mb-1">
          {{ $t('Date') }}
        </label>
        <PhotoDateInput id="taken_at" :key="editKey" v-model="form.date" with-time />
        <p class="mt-1 text-xs text-surface-400">{{ $t('Vieille photo ? Choisissez « Année » ou « Décennie » si vous ne connaissez pas le jour exact.') }}</p>
      </div>

      <!-- Document (lettre, acte, journal) : rangé dans « Documents », avec son texte -->
      <div v-if="media.type === 'photo'" class="flex flex-col gap-2">
        <label class="flex items-center gap-2 text-sm text-surface-700">
          <input id="is_document" v-model="form.is_document" type="checkbox" class="rounded border-surface-300 text-brand-600 focus:ring-brand-500" />
          {{ $t('C’est un document (lettre, acte, journal…)') }}
        </label>
        <div v-if="form.is_document">
          <label for="transcription" class="block text-sm font-medium text-surface-700 mb-1">{{ $t('Texte du document') }}</label>
          <textarea
            id="transcription"
            v-model="form.transcription"
            rows="8"
            class="w-full px-3 py-2 border border-surface-300 rounded-lg text-sm focus:outline-hidden focus:ring-2 focus:ring-brand-500 focus:border-brand-500"
            :placeholder="$t('Recopiez le texte du document : il deviendra lisible sur téléphone et retrouvable par la recherche.')"
          ></textarea>
        </div>
      </div>

      <div class="flex justify-end gap-2">
        <button
          type="button"
          @click="cancelEditing"
          class="px-4 py-2 text-sm font-medium text-surface-700 bg-white border border-surface-300 rounded-lg hover:bg-surface-50"
        >
          {{ $t('Annuler') }}
        </button>
        <button
          type="submit"
          :disabled="saving"
          class="px-4 py-2 text-sm font-medium text-white bg-action rounded-lg hover:bg-action-hover disabled:opacity-50"
        >
          {{ saving ? $t('Enregistrement...') : $t('Enregistrer') }}
        </button>
      </div>
    </form>

    <!-- View Mode -->
    <dl v-else class="space-y-3">
      <!-- Traduction automatique du titre, de la description et du texte. -->
      <TranslateButton v-if="media.title || media.description || media.transcription" :tr="tr" />
      <div v-if="media.title || media.description">
        <dt class="text-sm font-medium text-surface-500">{{ $t('Titre') }}</dt>
        <dd class="mt-1 text-sm text-surface-900">{{ tr.text(media.title) || '—' }}</dd>
      </div>

      <div v-if="media.description">
        <dt class="text-sm font-medium text-surface-500">{{ $t('Description') }}</dt>
        <dd class="mt-1 text-sm text-surface-900 whitespace-pre-wrap">{{ tr.text(media.description) }}</dd>
      </div>

      <div v-if="media.transcription">
        <dt class="text-sm font-medium text-surface-500 flex items-center gap-2">
          {{ $t('Texte du document') }}
          <span v-if="media.transcription_source === 'ocr'" class="px-1.5 rounded bg-surface-100 text-[11px] font-semibold text-surface-500">{{ $t('lu automatiquement') }}</span>
        </dt>
        <dd class="mt-1 text-sm text-surface-900 whitespace-pre-wrap max-h-80 overflow-y-auto">{{ tr.text(media.transcription) }}</dd>
      </div>

      <div>
        <dt class="text-sm font-medium text-surface-500">{{ $t('Nom du fichier') }}</dt>
        <dd class="mt-1 text-sm text-surface-900">{{ media.original_name }}</dd>
      </div>

      <div>
        <dt class="text-sm font-medium text-surface-500">{{ $t('Type') }}</dt>
        <dd class="mt-1">
          <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-brand-100 text-brand-800">
            {{ formatType(media.type) }}
          </span>
        </dd>
      </div>

      <div>
        <dt class="text-sm font-medium text-surface-500">{{ $t('Taille') }}</dt>
        <dd class="mt-1 text-sm text-surface-900">{{ formatFileSize(media.size) }}</dd>
      </div>

      <div v-if="media.width && media.height">
        <dt class="text-sm font-medium text-surface-500">{{ $t('Dimensions') }}</dt>
        <dd class="mt-1 text-sm text-surface-900">{{ media.width }} x {{ media.height }}px</dd>
      </div>

      <div v-if="media.duration">
        <dt class="text-sm font-medium text-surface-500">{{ $t('Durée') }}</dt>
        <dd class="mt-1 text-sm text-surface-900">{{ formatDuration(media.duration) }}</dd>
      </div>

      <div>
        <dt class="text-sm font-medium text-surface-500">{{ $t('Téléchargé le') }}</dt>
        <dd class="mt-1 text-sm text-surface-900">{{ formatDateTime(media.uploaded_at) }}</dd>
      </div>

      <div v-if="media.taken_at">
        <dt class="text-sm font-medium text-surface-500">{{ $t('Pris le') }}</dt>
        <dd class="mt-1 text-sm text-surface-900">{{ formatMediaDate(media, { withTime: true }) }}</dd>
      </div>

      <div v-if="media.user">
        <dt class="text-sm font-medium text-surface-500">{{ $t('Uploadé par') }}</dt>
        <dd class="mt-1 text-sm text-surface-900">{{ media.user.name }}</dd>
      </div>

      <!-- Bloc technique vidéo -->
      <template v-if="media.type === 'video' && hasVideoMetadata">
        <div class="pt-3 mt-1 border-t border-surface-100">
          <dt class="text-xs font-semibold text-surface-400 uppercase tracking-wide mb-2">{{ $t('Technique') }}</dt>
          <div class="space-y-2">
            <div v-if="media.resolution_label" class="flex justify-between items-center">
              <span class="text-sm text-surface-500">{{ $t('Résolution') }}</span>
              <span class="text-sm font-medium text-surface-900">{{ media.resolution_label }}</span>
            </div>
            <div v-if="media.fps" class="flex justify-between items-center">
              <span class="text-sm text-surface-500">{{ $t('Fréquence') }}</span>
              <span class="text-sm font-medium text-surface-900">{{ Number(media.fps).toFixed(2) }} fps</span>
            </div>
            <div v-if="media.video_codec" class="flex justify-between items-center">
              <span class="text-sm text-surface-500">{{ $t('Codec vidéo') }}</span>
              <span class="text-sm font-medium text-surface-900 uppercase">{{ media.video_codec }}</span>
            </div>
            <div v-if="media.audio_codec" class="flex justify-between items-center">
              <span class="text-sm text-surface-500">{{ $t('Codec audio') }}</span>
              <span class="text-sm font-medium text-surface-900 uppercase">{{ media.audio_codec }}</span>
            </div>
            <div v-if="media.bitrate" class="flex justify-between items-center">
              <span class="text-sm text-surface-500">{{ $t('Débit') }}</span>
              <span class="text-sm font-medium text-surface-900">{{ media.bitrate }} kb/s</span>
            </div>
          </div>
        </div>
      </template>
    </dl>
    </div>
  </div>
</template>

<script setup>
import { ref, reactive, computed, onMounted, nextTick } from 'vue';
import axios from 'axios';
import { useToast } from '@/Composables/useToast';
import { formatFileSize, formatDuration, formatDateTime, formatMediaDate } from '@/utils/format';
import PhotoDateInput from '@/Components/PhotoDateInput.vue';
import { t } from '@/i18n';
import TranslateButton from '@/Components/TranslateButton.vue';
import { useContentTranslation } from '@/Composables/useContentTranslation';

const toast = useToast();

const props = defineProps({
  media: {
    type: Object,
    required: true,
  },
  // Corriger les détails : tout membre qui voit la photo (MediaPolicy::editDetails).
  canEdit: {
    type: Boolean,
    default: true,
  },
  // Arrivée par le crayon de la visionneuse : formulaire ouvert d'emblée.
  editOnOpen: {
    type: Boolean,
    default: false,
  },
});

const tr = useContentTranslation(() => `/media/${props.media.id}/translation`, { source: () => [props.media.title, props.media.description, props.media.transcription] });

const hasVideoMetadata = computed(() => {
  const m = props.media;
  return !!(m.resolution_label || m.fps || m.video_codec || m.audio_codec || m.bitrate);
});

const emit = defineEmits(['updated']);

const isEditing = ref(false);
// Téléphone : replié par défaut ; toujours ouvert en édition (et sur desktop via CSS).
const open = ref(false);
const expanded = computed(() => open.value || isEditing.value);
const saving = ref(false);

// Convertit une date ISO en valeur d'<input type="datetime-local"> (heure locale).
const toLocalInput = (value) => {
  if (!value) return '';
  const d = new Date(value);
  if (isNaN(d)) return '';
  const pad = (n) => String(n).padStart(2, '0');
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`;
};

// Date à précision variable (jour exact avec l'heure, mois, année, décennie).
const dateOf = (media) => {
  const precision = media.taken_at_precision && media.taken_at_precision !== 'day' ? media.taken_at_precision : null;
  return { date: precision ? (media.taken_at ? String(media.taken_at).slice(0, 10) : null) : (toLocalInput(media.taken_at) || null), precision };
};

const form = reactive({
  title: props.media.title || '',
  description: props.media.description || '',
  date: dateOf(props.media),
  is_document: !!props.media.is_document,
  transcription: props.media.transcription || '',
});
// Recrée le champ date à chaque ouverture (il lit sa valeur au montage).
const editKey = ref(0);

defineExpose({ edit: () => startEditing() });

const startEditing = () => {
  form.title = props.media.title || '';
  form.description = props.media.description || '';
  form.date = dateOf(props.media);
  form.is_document = !!props.media.is_document;
  form.transcription = props.media.transcription || '';
  editKey.value += 1;
  isEditing.value = true;
};

const root = ref(null);
onMounted(async () => {
  if (!props.editOnOpen || !props.canEdit) return;
  startEditing();
  await nextTick();
  root.value?.scrollIntoView({ block: 'center', behavior: 'smooth' });
});

const cancelEditing = () => {
  isEditing.value = false;
};

const save = async () => {
  saving.value = true;
  try {
    const response = await axios.put(`/media/${props.media.id}`, {
      title: form.title || null,
      description: form.description || null,
      taken_at: form.date.date || null,
      taken_at_precision: form.date.precision,
      ...(props.media.type === 'photo' && form.is_document !== !!props.media.is_document ? { is_document: form.is_document } : {}),
      ...(form.transcription !== (props.media.transcription || '') ? { transcription: form.transcription || null } : {}),
    });
    isEditing.value = false;
    emit('updated', response.data.media);
  } catch (error) {
    console.error('Failed to update media:', error);
    toast.error(error.response?.data?.message || t('Impossible de mettre à jour le média.'));
  } finally {
    saving.value = false;
  }
};

const formatType = (type) => {
  const types = { photo: t('Photo'), video: t('Vidéo'), document: t('Document') };
  if (type === 'photo' && props.media.is_document) return t('Document');
  return types[type] || type;
};

</script>
