<template>
  <div class="media-uploader">
    <!-- ================= 1. Choix des photos ================= -->
    <div
      v-if="phase === 'select' && items.length === 0"
      class="rounded-2xl border-2 border-dashed px-5 py-10 sm:py-12 text-center transition-colors duration-200"
      :class="isDragging ? 'border-brand-500 bg-brand-50' : 'border-surface-300'"
      @dragover.prevent="isDragging = true"
      @dragleave="isDragging = false"
      @drop.prevent="handleDrop"
    >
      <div class="mx-auto w-16 h-16 rounded-2xl bg-brand-100 flex items-center justify-center">
        <svg class="w-9 h-9 text-brand-600" fill="none" stroke="currentColor" stroke-width="1.6" viewBox="0 0 24 24">
          <path stroke-linecap="round" stroke-linejoin="round" d="M2.25 15.75l5.159-5.159a2.25 2.25 0 013.182 0l5.159 5.159m-1.5-1.5l1.409-1.409a2.25 2.25 0 013.182 0l2.909 2.909M3.75 21h16.5A2.25 2.25 0 0022.5 18.75V5.25A2.25 2.25 0 0020.25 3H3.75A2.25 2.25 0 001.5 5.25v13.5A2.25 2.25 0 003.75 21zm9-12h.008v.008H12.75V9zm.375 0a.375.375 0 11-.75 0 .375.375 0 01.75 0z" />
        </svg>
      </div>

      <label
        for="file-upload"
        data-tour="upload-pick"
        class="mt-6 inline-flex items-center justify-center gap-2 w-full sm:w-auto px-7 py-4 rounded-xl bg-action hover:bg-action-hover text-white text-lg font-semibold shadow-warm-md cursor-pointer transition"
      >
        <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
          <path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15" />
        </svg>
        {{ isTouch ? $t('Choisir dans mes photos') : $t('Choisir des photos') }}
      </label>
      <input
        id="file-upload"
        ref="fileInput"
        type="file"
        class="sr-only"
        multiple
        accept="image/*,video/*"
        @change="handleFileSelect"
      />

      <p v-if="!isTouch" class="mt-3 text-surface-500">{{ $t('ou glissez-les directement ici') }}</p>
      <p class="mt-4 text-sm text-surface-500">
        {{ $t('Photos et vidéos, autant que vous voulez.') }}
        <label for="doc-upload" class="text-brand-700 dark:text-brand-300 underline underline-offset-2 cursor-pointer">{{ $t('Un document (PDF, Word) ?') }}</label>
      </p>
      <input
        id="doc-upload"
        type="file"
        class="sr-only"
        multiple
        accept="application/pdf,application/msword,application/vnd.openxmlformats-officedocument.wordprocessingml.document"
        @change="handleFileSelect"
      />
    </div>

    <!-- ================= 2. Sélection / envoi en cours ================= -->
    <div v-else-if="phase !== 'done'">
      <div class="flex flex-wrap items-baseline justify-between gap-2 mb-3">
        <h2 class="text-lg font-semibold text-surface-900">
          <template v-if="phase === 'uploading'">{{ $t('Envoi en cours… :done / :total', { done: doneCount, total: items.length }) }}</template>
          <template v-else>{{ chosenText(items.length) }}</template>
        </h2>
        <label v-if="phase === 'select'" for="file-upload-more" class="text-sm font-medium text-brand-700 dark:text-brand-300 cursor-pointer">
          {{ $t('+ En ajouter') }}
        </label>
        <input id="file-upload-more" type="file" class="sr-only" multiple accept="image/*,video/*" @change="handleFileSelect" />
      </div>

      <!-- Barre de progression globale -->
      <div v-if="phase === 'uploading'" class="mb-4">
        <div class="w-full bg-surface-200 rounded-full h-2.5 overflow-hidden">
          <div class="bg-action h-2.5 rounded-full transition-all duration-300" :style="{ width: `${globalProgress}%` }"></div>
        </div>
        <p class="mt-2 text-sm text-surface-600 flex items-center gap-1.5">
          <svg class="w-4 h-4 text-brand-500 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M10.5 1.5H8.25A2.25 2.25 0 006 3.75v16.5a2.25 2.25 0 002.25 2.25h7.5A2.25 2.25 0 0018 20.25V3.75a2.25 2.25 0 00-2.25-2.25H13.5m-3 0V3h3V1.5m-3 0h3m-3 18.75h3" /></svg>
          {{ nativeApp ? $t("Vous pouvez utiliser votre téléphone : l'envoi continue.") : $t("Gardez cette page ouverte jusqu'à la fin de l'envoi.") }}
        </p>
      </div>

      <!-- Vignettes -->
      <div class="grid grid-cols-4 sm:grid-cols-6 lg:grid-cols-8 gap-1.5 sm:gap-2 max-h-[52vh] overflow-y-auto pr-0.5">
        <div
          v-for="item in items"
          :key="item.id"
          class="relative aspect-square rounded-lg overflow-hidden bg-surface-100"
        >
          <img
            v-if="item.previewUrl && !item.previewFailed"
            :src="item.previewUrl"
            :alt="item.name"
            loading="lazy"
            decoding="async"
            class="w-full h-full object-cover"
            @error="item.previewFailed = true"
          />
          <div v-else class="w-full h-full flex flex-col items-center justify-center gap-1 p-1"
               :class="isVideo(item.type) ? 'bg-violet-50 dark:bg-violet-500/10' : 'bg-surface-50'">
            <svg v-if="isVideo(item.type)" class="w-7 h-7 text-violet-500" fill="currentColor" viewBox="0 0 24 24"><path d="M8 5v14l11-7z" /></svg>
            <svg v-else class="w-7 h-7 text-surface-400" fill="none" stroke="currentColor" stroke-width="1.6" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M19.5 14.25v-2.625a3.375 3.375 0 00-3.375-3.375h-1.5A1.125 1.125 0 0113.5 7.125v-1.5a3.375 3.375 0 00-3.375-3.375H8.25m2.25 0H5.625c-.621 0-1.125.504-1.125 1.125v17.25c0 .621.504 1.125 1.125 1.125h12.75c.621 0 1.125-.504 1.125-1.125V11.25a9 9 0 00-9-9z" /></svg>
            <span class="text-[10px] leading-tight text-surface-500 text-center line-clamp-2 break-all">{{ item.name }}</span>
          </div>

          <!-- Retirer (avant envoi) -->
          <button
            v-if="phase === 'select'"
            type="button"
            class="absolute top-1 right-1 w-6 h-6 rounded-full bg-black/55 text-white flex items-center justify-center"
            :aria-label="$t('Retirer :name', { name: item.name })"
            @click="removeItem(item.id)"
          >
            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="3" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" /></svg>
          </button>

          <!-- État pendant l'envoi -->
          <div v-if="item.status === 'uploading' || item.status === 'pending'" class="absolute inset-0 bg-white/45 dark:bg-black/40 flex items-end">
            <div class="w-full h-1.5 bg-black/10">
              <div class="h-1.5 bg-action transition-all duration-200" :style="{ width: `${Math.round(item.progress * 100)}%` }"></div>
            </div>
          </div>
          <div v-else-if="item.status === 'done'" class="absolute top-1 right-1 w-6 h-6 rounded-full bg-green-500 flex items-center justify-center shadow-xs">
            <svg class="w-3.5 h-3.5 text-white" fill="none" stroke="currentColor" stroke-width="3" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7" /></svg>
          </div>
          <div v-else-if="item.status === 'error'" class="absolute inset-0 bg-red-600/45 flex items-center justify-center" :title="item.error">
            <svg class="w-7 h-7 text-white" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m0 3.75h.008M21 12a9 9 0 11-18 0 9 9 0 0118 0z" /></svg>
          </div>
        </div>
      </div>

      <!-- Options avant envoi -->
      <div v-if="phase === 'select'" class="mt-5 space-y-3">
        <label
          v-if="shareCircle"
          class="flex items-start gap-3 rounded-xl border border-surface-200 px-4 py-3 cursor-pointer"
          :class="shareWithCircle ? 'bg-brand-50 border-brand-200 dark:bg-brand-500/10 dark:border-brand-500/30' : ''"
        >
          <input v-model="shareWithCircle" type="checkbox" class="mt-0.5 h-5 w-5 rounded border-surface-300 text-brand-600 focus:ring-brand-500" />
          <span>
            <span class="block font-medium text-surface-900">{{ $t('Partager avec « :name »', { name: shareCircle.name }) }}</span>
            <span class="block text-sm text-surface-500">{{ $t('Les membres pourront les voir. Décochez pour les garder pour vous.') }}</span>
          </span>
        </label>

        <!-- Album : toujours visible, c'est par lui que la famille retrouve les photos -->
        <div v-if="!targetAlbumId" class="rounded-xl border border-surface-200 px-4 py-3">
            <p class="font-medium text-surface-900 mb-2">{{ $t('Ranger dans un album ?') }}</p>
            <div class="flex rounded-lg bg-surface-100 p-1 text-sm font-medium">
              <button
                v-for="opt in albumModeOptions"
                :key="opt.value"
                type="button"
                class="flex-1 min-h-10 rounded-md px-2 py-1.5 transition"
                :class="albumMode === opt.value ? 'bg-white text-surface-900 shadow-xs' : 'text-surface-600 hover:text-surface-800'"
                :aria-pressed="albumMode === opt.value"
                @click="albumMode = opt.value"
              >
                {{ opt.label }}
              </button>
            </div>
            <AlbumPicker v-if="albumMode === 'existing' && ownedAlbums.length" v-model="selectedAlbumId" :albums="ownedAlbums" class="mt-3" />
            <p v-if="privateAlbumChosen" class="mt-2 text-sm text-surface-500">
              {{ $t('Cet album est privé : « :name » verra les photos, mais pas l’album.', { name: shareCircle.name }) }}
            </p>
            <p v-if="albumMode === 'existing' && !loadingAlbums && ownedAlbums.length === 0" class="mt-2 text-xs text-surface-500">
              {{ $t("Aucun album pour l'instant : choisissez « Nouvel album ».") }}
            </p>
            <input
              v-else-if="albumMode === 'new'"
              v-model="newAlbumName"
              type="text"
              :placeholder="$t('Nom du nouvel album (ex. Noël 2025)')"
              class="form-input mt-3 w-full"
            />
            <p v-if="albumMode === 'new' && shareCircle" class="mt-2 text-sm text-surface-500">
              {{ shareWithCircle ? $t('L’album sera visible par « :name », comme les photos.', { name: shareCircle.name }) : $t('L’album restera privé, comme les photos.') }}
            </p>
        </div>

        <div class="flex flex-col-reverse sm:flex-row gap-3 pt-1">
          <button type="button" class="btn-secondary sm:w-auto" @click="clearAll">{{ $t('Annuler') }}</button>
          <button
            type="button"
            class="flex-1 inline-flex items-center justify-center gap-2 px-6 py-3.5 rounded-xl bg-action hover:bg-action-hover text-white text-base font-semibold shadow-warm-sm transition disabled:opacity-50 disabled:cursor-not-allowed"
            :disabled="!canUpload"
            @click="startUpload"
          >
            <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M3 16.5v2.25A2.25 2.25 0 005.25 21h13.5A2.25 2.25 0 0021 18.75V16.5m-13.5-9L12 3m0 0l4.5 4.5M12 3v13.5" /></svg>
            {{ sendText(items.length) }}
          </button>
        </div>
      </div>
    </div>

    <!-- ================= 3. Bilan ================= -->
    <div v-else class="text-center py-6">
      <div class="mx-auto w-16 h-16 rounded-full flex items-center justify-center"
           :class="failedItems.length && !doneItems.length ? 'bg-red-100 dark:bg-red-500/15' : 'bg-green-100 dark:bg-green-500/15'">
        <svg v-if="doneItems.length" class="w-9 h-9 text-green-600 dark:text-green-400" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7" /></svg>
        <svg v-else class="w-9 h-9 text-red-600" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" /></svg>
      </div>
      <h2 class="mt-4 font-display text-2xl text-surface-900">
        <template v-if="doneItems.length">{{ addedText(doneItems.length) }}</template>
        <template v-else>{{ $t("L'envoi n'a pas abouti") }}</template>
      </h2>
      <ul class="mt-3 space-y-1 text-surface-600">
        <li v-if="summary.sharedWith">{{ sharedText(doneItems.length, summary.sharedWith) }}</li>
        <li v-if="summary.albumName">{{ filedText(doneItems.length, summary.albumName) }}</li>
        <li v-if="summary.warning" class="text-amber-700 dark:text-amber-300">{{ summary.warning }}</li>
        <li v-if="convertingCount" class="text-sm font-medium text-amber-700 dark:text-amber-300">{{ $tc(':count vidéo est en cours de conversion : elle sera lisible dans quelques minutes (un long film peut prendre un quart d’heure).|:count vidéos sont en cours de conversion : elles seront lisibles dans quelques minutes (un long film peut prendre un quart d’heure).', convertingCount) }}</li>
        <li v-if="doneItems.length" class="text-sm text-surface-500">{{ $t('Dates, lieux et visages sont reconnus automatiquement dans les minutes qui suivent.') }}</li>
      </ul>

      <div v-if="failedItems.length" class="mt-5 mx-auto max-w-md rounded-xl bg-red-50 dark:bg-red-500/10 border border-red-200 dark:border-red-500/30 px-4 py-3 text-left">
        <p class="text-sm font-medium text-red-800 dark:text-red-200">
          {{ failedText(failedItems.length) }}
        </p>
        <button type="button" class="mt-2 btn-primary" @click="retryFailed">{{ $t('Réessayer') }}</button>
      </div>

      <div class="mt-6 flex flex-col sm:flex-row justify-center gap-3">
        <Link v-if="summary.albumId" :href="`/albums/${summary.albumId}`" class="btn-primary">{{ $t('Voir l’album') }}</Link>
        <Link v-else-if="doneItems.length && !targetAlbumId" href="/media" class="btn-primary">{{ $t('Voir mes photos') }}</Link>
        <button v-if="doneItems.length && !targetAlbumId && !summary.albumName" type="button" class="btn-secondary" @click="emit('organize', doneItems.map((i) => i.media.id))">
          {{ $t('Ranger dans un album') }}
        </button>
        <button type="button" class="btn-secondary" @click="clearAll">{{ $t("Ajouter d'autres photos") }}</button>
      </div>
    </div>

    <!-- Fichiers refusés à la sélection -->
    <p v-if="sharedFailed" class="mt-4 rounded-xl bg-amber-50 dark:bg-amber-500/10 border border-amber-200 dark:border-amber-500/30 px-4 py-3 text-sm text-amber-800 dark:text-amber-200">
      {{ $tc("Un fichier partagé n'a pas pu être lu : partagez-le de nouveau.|:count fichiers partagés n'ont pas pu être lus : partagez-les de nouveau.", sharedFailed) }}
    </p>
    <div v-if="rejected.length" class="mt-4 rounded-xl bg-amber-50 dark:bg-amber-500/10 border border-amber-200 dark:border-amber-500/30 px-4 py-3 text-sm text-amber-800 dark:text-amber-200">
      {{ $tc(':count fichier ignoré : :list|:count fichiers ignorés : :list', rejected.length, { list: rejected.slice(0, 3).join(' · ') }) }}<span v-if="rejected.length > 3"> …</span>
    </div>
  </div>
</template>

<script setup>
import { ref, computed, watch, onMounted, onBeforeUnmount } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import axios from 'axios';
import AlbumPicker from '@/Components/AlbumPicker.vue';
import { fetchTargetAlbums, shareAlbumWithCircle, createAlbumWithMedia, addMediaToAlbum } from '@/utils/albums';
import { useCircle } from '@/Composables/useCircle';
import { useConfirm } from '@/Composables/useConfirm';
import { apiError } from '@/utils/apiError';
import { takePendingFiles } from '@/utils/pendingUpload';
import { takeSharedFiles } from '@/utils/sharedFiles';
import { putBlob, withRetry } from '@/utils/retry';
import { isNativeApp, setBackGuard, setNativeUploading } from '@/utils/nativeApp';
import { t, tc } from '@/i18n';

// `album-attached` : { albumId, albumName, count, isNew } ; `organize` : ids
// envoyés, pour proposer un rangement en album après coup.
const emit = defineEmits(['upload-complete', 'album-attached', 'organize']);

const props = defineProps({
  // Album cible imposé (ex. modale « Ajouter des médias » d'un album) :
  // masque le choix de destination et rattache automatiquement après upload.
  targetAlbumId: {
    type: String,
    default: null,
  },
});

// ---------------------------------------------------------------- appareil
const isTouch = typeof window !== 'undefined' && window.matchMedia?.('(pointer: coarse)').matches;

// ---------------------------------------------------------------- partage
// Cercle courant : les photos y sont partagées par défaut (sinon personne
// d'autre ne les voit). Sans objet dans la modale d'un album.
const { current: currentCircle } = useCircle();
const shareCircle = computed(() => (props.targetAlbumId ? null : currentCircle.value));
const shareWithCircle = ref(true);

// ---------------------------------------------------------------- album
const albumModeOptions = [
  { value: 'none', label: t('Aucun') },
  { value: 'existing', label: t('Album existant') },
  { value: 'new', label: t('Nouvel album') },
];
const albumMode = ref('none');
const selectedAlbumId = ref(null);
const newAlbumName = ref('');
const ownedAlbums = ref([]);
const loadingAlbums = ref(false);
const privateAlbumChosen = computed(() => {
  if (albumMode.value !== 'existing' || !shareCircle.value || !shareWithCircle.value) return false;
  const album = ownedAlbums.value.find((a) => a.id === selectedAlbumId.value);
  return !!album && Array.isArray(album.household_ids) && album.household_ids.length === 0;
});

onMounted(async () => {
  // Fichiers choisis depuis la feuille « Ajouter » (barre d'onglets) :
  // on les prend en charge directement, sans second sélecteur.
  const pending = takePendingFiles();
  if (pending.length) addFiles(pending);

  // Arrivée par « Partager → MemoryLane » depuis Google Photos / la Galerie :
  // fichiers repris du service worker ; plusieurs photos → « Nouvel album »
  // proposé d'office (on peut toujours changer ou ne rien ranger).
  if (!props.targetAlbumId && new URLSearchParams(window.location.search).has('partage')) {
    const { files: shared, failed } = await takeSharedFiles();
    sharedFailed.value = failed;
    if (shared.length) {
      addFiles(shared);
      if (shared.length > 1) {
        albumMode.value = 'new';
      }
    }
  }

  if (props.targetAlbumId) return;
  loadingAlbums.value = true;
  try {
    ownedAlbums.value = await fetchTargetAlbums({ circleId: currentCircle.value?.id });
  } catch (e) {
    console.error('Chargement des albums impossible :', e);
  } finally {
    loadingAlbums.value = false;
  }
});

// ---------------------------------------------------------------- éléments
const fileInput = ref(null);
const isDragging = ref(false);
const items = ref([]);
const rejected = ref([]);
// Fichiers partagés que l'application n'a pas pu lire.
const sharedFailed = ref(0);
const phase = ref('select'); // select | uploading | done
const summary = ref({});
let idCounter = 0;
// (crypto.randomUUID n'existe qu'en HTTPS : une installation locale en http n'en a pas.)
const newUploadKey = () => Array.from(crypto.getRandomValues(new Uint8Array(16)), (b) => b.toString(16).padStart(2, '0')).join('');

const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/heic', 'image/heif', 'image/tiff'];
const VIDEO_TYPES = [
  'video/mp4', 'video/quicktime', 'video/x-msvideo', 'video/x-matroska', 'video/webm',
  // Vieux formats (caméscope, DVD, vieux téléphones) : convertis en MP4 optimisé après l'envoi.
  'video/mpeg', 'video/mp2t', 'video/vnd.dlna.mpeg-tts', 'video/3gpp', 'video/x-ms-wmv', 'video/x-flv', 'video/dv',
];
const DOC_TYPES = [
  'application/pdf',
  'application/msword',
  'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
];
// Types dont file.type peut être vide selon le navigateur.
const EXT_MIME = {
  mp4: 'video/mp4', mov: 'video/quicktime', avi: 'video/x-msvideo',
  mkv: 'video/x-matroska', webm: 'video/webm', m4v: 'video/mp4',
  mpg: 'video/mpeg', mpeg: 'video/mpeg', mpe: 'video/mpeg', m2v: 'video/mpeg', vob: 'video/mpeg',
  mts: 'video/mp2t', m2ts: 'video/mp2t', ts: 'video/mp2t', '3gp': 'video/3gpp', '3g2': 'video/3gpp',
  wmv: 'video/x-ms-wmv', flv: 'video/x-flv', dv: 'video/dv',
  heic: 'image/heic', heif: 'image/heif', tif: 'image/tiff', tiff: 'image/tiff',
};

const KNOWN_TYPES = new Set([...IMAGE_TYPES, ...VIDEO_TYPES, ...DOC_TYPES]);
const resolveMime = (file) => {
  if (KNOWN_TYPES.has(file.type)) return file.type;
  // Type vide ou variante selon le navigateur (« video/x-mpeg », « video/mpg »…) : l'extension tranche.
  const ext = file.name.split('.').pop()?.toLowerCase();
  return EXT_MIME[ext] || file.type || '';
};
const isVideo = (mime) => mime.startsWith('video/');

// « 3 photos choisies », « 2 vidéos ajoutées », « 4 éléments ajoutés » :
// une phrase complète par nature (photo, vidéo, élément) pour les accords.
const mediaKind = computed(() => {
  const all = items.value;
  if (all.length && all.every((i) => i.type.startsWith('image/'))) return 'photo';
  if (all.length && all.every((i) => isVideo(i.type))) return 'video';
  return 'item';
});
const byKind = (texts) => texts[mediaKind.value];
const chosenText = (n) => byKind({
  photo: tc(':count photo choisie|:count photos choisies', n),
  video: tc(':count vidéo choisie|:count vidéos choisies', n),
  item: tc(':count élément choisi|:count éléments choisis', n),
});
const sendText = (n) => byKind({
  photo: tc('Envoyer :count photo|Envoyer :count photos', n),
  video: tc('Envoyer :count vidéo|Envoyer :count vidéos', n),
  item: tc('Envoyer :count élément|Envoyer :count éléments', n),
});
const addedText = (n) => byKind({
  photo: tc(':count photo ajoutée !|:count photos ajoutées !', n),
  video: tc(':count vidéo ajoutée !|:count vidéos ajoutées !', n),
  item: tc(':count élément ajouté !|:count éléments ajoutés !', n),
});
const sharedText = (n, name) => (mediaKind.value === 'item'
  ? tc('Partagé avec « :name ».|Partagés avec « :name ».', n, { name })
  : tc('Partagée avec « :name ».|Partagées avec « :name ».', n, { name }));
const filedText = (n, name) => (mediaKind.value === 'item'
  ? tc("Rangé dans l'album « :name ».|Rangés dans l'album « :name ».", n, { name })
  : tc("Rangée dans l'album « :name ».|Rangées dans l'album « :name ».", n, { name }));
const failedText = (n) => byKind({
  photo: tc(":count photo n'a pas pu être envoyée (connexion coupée ?).|:count photos n'ont pas pu être envoyées (connexion coupée ?).", n),
  video: tc(":count vidéo n'a pas pu être envoyée (connexion coupée ?).|:count vidéos n'ont pas pu être envoyées (connexion coupée ?).", n),
  item: tc(":count élément n'a pas pu être envoyé (connexion coupée ?).|:count éléments n'ont pas pu être envoyés (connexion coupée ?).", n),
});

// Au-delà de ce seuil (ou pour toute vidéo), upload multipart direct vers S3
// (contourne les limites 2 Go de PHP/nginx, reprise part par part).
const DIRECT_UPLOAD_THRESHOLD = 100 * 1024 * 1024; // 100 Mo
const MAX_VIDEO_SIZE = 20 * 1024 * 1024 * 1024; // 20 Go
const MAX_DEFAULT_SIZE = 2097152000; // 2 Go

// (un TIFF passe toujours par le serveur, qui le convertit en JPEG)
const needsDirectUpload = (file) => isVideo(resolveMime(file))
  || (file.size > DIRECT_UPLOAD_THRESHOLD && resolveMime(file) !== 'image/tiff');

const handleDrop = (e) => {
  isDragging.value = false;
  addFiles(Array.from(e.dataTransfer.files));
};

const handleFileSelect = (e) => {
  addFiles(Array.from(e.target.files));
  e.target.value = '';
};

const addFiles = (files) => {
  rejected.value = [];
  for (const file of files) {
    const mime = resolveMime(file);
    const ok = IMAGE_TYPES.includes(mime) || VIDEO_TYPES.includes(mime) || DOC_TYPES.includes(mime);
    if (!ok) {
      rejected.value.push(t(':name (format non pris en charge)', { name: file.name }));
      continue;
    }
    if (file.size > (isVideo(mime) ? MAX_VIDEO_SIZE : MAX_DEFAULT_SIZE)) {
      rejected.value.push(t(':name (trop lourd)', { name: file.name }));
      continue;
    }
    items.value.push({
      id: ++idCounter,
      uploadKey: newUploadKey(),
      file,
      name: file.name,
      size: file.size,
      type: mime,
      previewUrl: mime.startsWith('image/') ? URL.createObjectURL(file) : null,
      previewFailed: false,
      status: 'pending',
      progress: 0,
      error: null,
      media: null,
    });
  }
};

const revoke = (item) => item.previewUrl && URL.revokeObjectURL(item.previewUrl);

const removeItem = (id) => {
  const item = items.value.find((i) => i.id === id);
  if (item) revoke(item);
  items.value = items.value.filter((i) => i.id !== id);
};

const clearAll = () => {
  sharedFailed.value = 0;
  items.value.forEach(revoke);
  items.value = [];
  rejected.value = [];
  summary.value = {};
  phase.value = 'select';
  albumMode.value = 'none';
  selectedAlbumId.value = null;
  newAlbumName.value = '';
  if (fileInput.value) fileInput.value.value = '';
};

onBeforeUnmount(() => items.value.forEach(revoke));

const canUpload = computed(() => {
  if (!items.value.length) return false;
  if (albumMode.value === 'existing') return !!selectedAlbumId.value;
  if (albumMode.value === 'new') return newAlbumName.value.trim().length > 0;
  return true;
});

const doneItems = computed(() => items.value.filter((i) => i.status === 'done'));
// Vieux formats vidéo : convertis en MP4 après l'envoi (pas encore lisibles).
const convertingCount = computed(() => doneItems.value.filter((i) => i.media?.converting).length);
const failedItems = computed(() => items.value.filter((i) => i.status === 'error'));
const doneCount = computed(() => doneItems.value.length + failedItems.value.length);
const globalProgress = computed(() => {
  if (!items.value.length) return 0;
  const sum = items.value.reduce((acc, i) => acc + (i.status === 'done' || i.status === 'error' ? 1 : i.progress), 0);
  return Math.round((sum / items.value.length) * 100);
});

// ---------------------------------------------------------------- envoi
// Garde l'écran allumé pendant l'envoi (sinon le téléphone se verrouille et
// coupe tout) et prévient avant de quitter la page.
let wakeLock = null;
const requestWakeLock = async () => {
  try {
    if ('wakeLock' in navigator && document.visibilityState === 'visible') {
      wakeLock = await navigator.wakeLock.request('screen');
    }
  } catch (_) { /* non supporté ou refusé : sans gravité */ }
};
const releaseWakeLock = () => {
  wakeLock?.release?.().catch(() => {});
  wakeLock = null;
};
const onVisibility = () => {
  if (phase.value === 'uploading' && document.visibilityState === 'visible') requestWakeLock();
};
const onBeforeUnload = (e) => {
  if (phase.value === 'uploading') {
    e.preventDefault();
    e.returnValue = '';
  }
};
let removeRouterGuard = null;
const { confirm, answer } = useConfirm();
let askingToLeave = false;
// Départ confirmé : la visite relancée ne doit pas redemander.
let leaveConfirmed = false;

// Dans l'application : l'envoi continue quand on la quitte (notification avec
// la progression), et Retour demande confirmation au lieu d'abandonner l'envoi.
const nativeApp = isNativeApp();
if (nativeApp) {
  watch([phase, globalProgress], ([now, progress], [before] = []) => {
    if (now === 'uploading') setNativeUploading(true, t('Envoi de vos souvenirs…'), progress);
    else if (before === 'uploading') setNativeUploading(false);
  });
}
const onNativeBack = () => {
  router.visit('/dashboard'); // le garde ci-dessous demande confirmation
  return true;
};

const guardOn = () => {
  requestWakeLock();
  setBackGuard(onNativeBack);
  document.addEventListener('visibilitychange', onVisibility);
  window.addEventListener('beforeunload', onBeforeUnload);
  leaveConfirmed = false;
  removeRouterGuard = router.on('before', (event) => {
    const visit = event.detail.visit;
    if (phase.value !== 'uploading' || leaveConfirmed || visit.prefetch) return;
    // Le garde Inertia est synchrone : on suspend la navigation le temps de
    // la confirmation, puis on la relance à l'identique si l'on confirme.
    event.preventDefault();
    askingToLeave = true;
    confirm({
      title: t('Envoi en cours'),
      message: t("L'envoi n'est pas terminé. Quitter quand même ?"),
      confirmLabel: t('Quitter'),
      cancelLabel: t('Rester'),
      danger: true,
    }).then((ok) => {
      askingToLeave = false;
      if (!ok) return;
      leaveConfirmed = true;
      const { id, url, completed, cancelled, interrupted, ...options } = visit;
      // Visite échouée ou annulée : on resterait sur la page, le garde reprend.
      router.visit(url.href, { ...options, onFinish: () => { leaveConfirmed = false; } });
    });
  });
};
const guardOff = () => {
  releaseWakeLock();
  setBackGuard(null);
  // Envoi terminé pendant qu'on demandait « Quitter quand même ? » : plus d'objet.
  if (askingToLeave) answer(false);
  document.removeEventListener('visibilitychange', onVisibility);
  window.removeEventListener('beforeunload', onBeforeUnload);
  removeRouterGuard?.();
  removeRouterGuard = null;
};
onBeforeUnmount(() => {
  guardOff();
  setNativeUploading(false);
});

const CONCURRENCY = 3;

const runQueue = async (queue) => {
  let next = 0;
  const worker = async () => {
    while (next < queue.length) {
      const item = queue[next++];
      item.status = 'uploading';
      item.progress = 0;
      try {
        item.media = needsDirectUpload(item.file)
          ? await uploadViaMultipart(item.file, (f) => { item.progress = Math.min(f, 1); })
          : await uploadViaPost(item.file, (f) => { item.progress = Math.min(f, 1); }, item.uploadKey);
        item.status = 'done';
        item.progress = 1;
      } catch (err) {
        item.status = 'error';
        // Jamais de message technique (« Network Error », exception S3…) :
        // seul un refus de validation (422) est détaillé, en français.
        console.error(`Envoi de « ${item.file?.name} » impossible :`, err);
        item.error = apiError(err, t('Envoi impossible'));
      }
    }
  };
  await Promise.all(Array.from({ length: Math.min(CONCURRENCY, queue.length) }, worker));
};

const startUpload = async () => {
  await sendItems(items.value);
};

const retryFailed = async () => {
  const failed = failedItems.value;
  failed.forEach((i) => { i.status = 'pending'; i.progress = 0; i.error = null; });
  await sendItems(failed, { retry: true });
};

const sendItems = async (queue, { retry = false } = {}) => {
  phase.value = 'uploading';
  guardOn();
  const before = new Set(doneItems.value.map((i) => i.id));
  try {
    await runQueue(queue);
  } finally {
    guardOff();
  }

  const fresh = doneItems.value.filter((i) => !before.has(i.id));
  const freshIds = fresh.map((i) => i.media.id);
  const result = { ...(retry ? summary.value : {}) };

  if (freshIds.length) {
    await shareFresh(freshIds, result);
    await attachToChosenAlbum(freshIds, result);
    emit('upload-complete', fresh.map((i) => i.media));
  }

  summary.value = result;
  phase.value = 'done';
};

const shareFresh = async (ids, result) => {
  if (!shareCircle.value || !shareWithCircle.value) return;
  try {
    for (let i = 0; i < ids.length; i += 500) {
      await axios.post('/media/bulk/household', {
        media_ids: ids.slice(i, i + 500),
        household_id: shareCircle.value.id,
      });
    }
    result.sharedWith = shareCircle.value.name;
  } catch (e) {
    result.warning = t('Photos envoyées, mais le partage avec le cercle a échoué : réessayez depuis « Mes photos ».');
  }
};

// Rattache les médias tout juste envoyés à l'album choisi (créé si « nouveau »),
// ou directement à l'album cible quand il est imposé par le parent.
const attachToChosenAlbum = async (mediaIds, result) => {
  try {
    if (props.targetAlbumId) {
      await addMediaToAlbum(props.targetAlbumId, mediaIds);
      emit('album-attached', { albumId: props.targetAlbumId, albumName: '', count: mediaIds.length, isNew: false });
      return;
    }
    if (albumMode.value === 'new') {
      const album = await createAlbumWithMedia(newAlbumName.value.trim(), mediaIds);
      // Les envois suivants (réessai) vont dans le même album.
      albumMode.value = 'existing';
      selectedAlbumId.value = album.id;
      ownedAlbums.value.push({ id: album.id, name: album.name, media_count: mediaIds.length });
      result.albumName = album.name;
      result.albumId = album.id;
      // Photos partagées dans un album resté privé : personne ne le trouverait.
      if (shareCircle.value && shareWithCircle.value) {
        try {
          await shareAlbumWithCircle(album.id, shareCircle.value.id);
        } catch (e) {
          console.error("Partage de l'album impossible :", e);
          result.warning = t('Album créé, mais il est resté privé : partagez-le depuis sa page.');
        }
      }
      emit('album-attached', { albumId: album.id, albumName: album.name, count: mediaIds.length, isNew: true });
    } else if (albumMode.value === 'existing' && selectedAlbumId.value) {
      const album = ownedAlbums.value.find((a) => a.id === selectedAlbumId.value);
      await addMediaToAlbum(selectedAlbumId.value, mediaIds);
      result.albumName = album?.name ?? t('choisi');
      result.albumId = selectedAlbumId.value;
      emit('album-attached', { albumId: selectedAlbumId.value, albumName: album?.name ?? '', count: mediaIds.length, isNew: false });
    }
  } catch (e) {
    console.error("Ajout à l'album impossible :", e);
    result.warning = t("Photos envoyées, mais l'ajout à l'album a échoué.");
  }
};

// Petit upload synchrone classique (photos, docs) : POST multipart vers PHP.
// La clé d'envoi évite le doublon quand la photo est bien arrivée mais que la
// réponse s'est perdue : le serveur rend alors celle déjà enregistrée.
const uploadViaPost = async (file, onFraction, uploadKey) => {
  const formData = new FormData();
  formData.append('file', file);
  formData.append('upload_key', uploadKey);

  const response = await withRetry(() => axios.post('/media', formData, {
    onUploadProgress: (e) => {
      if (e.total) onFraction(e.loaded / e.total);
    },
  }));
  return response.data?.media || null;
};

// Clé de reprise en localStorage, propre à un fichier donné.
const LS_PREFIX = 'ml_upload_';
const fileKey = (file) => `${LS_PREFIX}${file.name}|${file.size}|${file.lastModified}`;

// Upload multipart direct vers S3 : chaque part est PUT directement sur le
// bucket via une URL présignée, sans passer par PHP/nginx. Reprend un upload
// interrompu du même fichier (les parts déjà sur S3 ne sont pas renvoyées).
const uploadViaMultipart = async (file, onFraction) => {
  const lsKey = fileKey(file);
  let sessionId = null;
  let partSize = null;
  let partCount = null;
  const uploadedMap = new Map(); // part_number -> etag déjà présents sur S3

  // Tentative de reprise d'un upload précédent de ce fichier.
  const savedId = localStorage.getItem(lsKey);
  if (savedId) {
    try {
      const { data } = await withRetry(() => axios.post('/media/uploads/status', { upload_session_id: savedId }));
      if (data.media) { // déjà terminé : seule la réponse s'était perdue
        localStorage.removeItem(lsKey);
        return data.media;
      }
      sessionId = data.upload_session_id;
      partSize = data.part_size;
      partCount = data.part_count;
      (data.uploaded_parts || []).forEach((p) => uploadedMap.set(p.part_number, p.etag));
    } catch (_) {
      localStorage.removeItem(lsKey); // session caduque -> on repart de zéro
    }
  }

  // Nouvel upload si pas de reprise possible.
  if (!sessionId) {
    const { data: init } = await withRetry(() => axios.post('/media/uploads/initiate', {
      original_name: file.name,
      mime_type: resolveMime(file),
      size: file.size,
    }));
    sessionId = init.upload_session_id;
    partSize = init.part_size;
    partCount = init.part_count;
    // Persiste AVANT d'envoyer les parts : une coupure reste reprenable.
    localStorage.setItem(lsKey, sessionId);
  }

  const parts = [];
  for (let n = 1; n <= partCount; n++) {
    if (uploadedMap.has(n)) {
      // Part déjà montée lors d'une tentative précédente : on la réutilise.
      parts.push({ part_number: n, etag: uploadedMap.get(n) });
      onFraction(n / partCount);
      continue;
    }
    const start = (n - 1) * partSize;
    const blob = file.slice(start, Math.min(start + partSize, file.size));
    const etag = await uploadPart(sessionId, n, blob, (loaded) => onFraction((start + loaded) / file.size));
    parts.push({ part_number: n, etag });
    onFraction(Math.min(1, (start + blob.size) / file.size));
  }

  // On n'abandonne PAS l'upload en cas d'erreur : la session est conservée
  // (localStorage + multipart S3) pour permettre la reprise au prochain essai.
  const { data: done } = await withRetry(() => axios.post('/media/uploads/complete', {
    upload_session_id: sessionId,
    parts,
  }));
  localStorage.removeItem(lsKey); // terminé : plus rien à reprendre
  return done.media;
};

// PUT d'une part vers S3. URL redemandée à chaque essai (elle expire) ; un
// refus du stockage (403 : URL périmée) se retente donc aussi.
const uploadPart = (sessionId, partNumber, blob, onLoaded) => withRetry(async () => {
  const { data } = await axios.post('/media/uploads/part-url', {
    upload_session_id: sessionId,
    part_number: partNumber,
  });
  try {
    return await putBlob(data.url, blob, onLoaded);
  } catch (e) {
    if (e.status === 403) e.status = undefined;
    throw e;
  }
});
</script>
