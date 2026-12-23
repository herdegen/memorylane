<template>
  <div id="frise" class="pt-9 pb-2 scroll-mt-16">
    <div class="flex items-center justify-between mb-4 px-4 sm:px-8">
      <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
        <h2 class="font-display text-xl sm:text-2xl font-semibold text-surface-900">{{ $t('Sa vie') }}</h2>
        <TranslateButton :tr="tr" />
      </div>
      <div class="flex items-center gap-2">
      <button
        v-if="hasPlayable"
        @click="playSlideshow"
        class="hidden sm:inline-flex items-center gap-1.5 px-3.5 py-1.5 max-sm:min-h-11 rounded-chip bg-action text-sm font-medium text-white hover:bg-action-hover transition"
        :title="$t('Lire le récit de sa vie')"
      >
        <svg class="w-3.5 h-3.5" fill="currentColor" viewBox="0 0 24 24"><path d="M8 5v14l11-7z" /></svg>
        {{ $t('Lire') }}
      </button>
      <!-- Récit de vie guidé, étape par étape : remplit la frise -->
      <Link
        v-if="canManage"
        data-tour="tell-life"
        :href="`/people/${personId}/recit`"
        class="inline-flex items-center gap-1.5 px-3.5 py-1.5 max-sm:min-h-11 rounded-chip bg-brand-50 border border-brand-200 text-sm font-medium text-brand-800 hover:bg-brand-100 transition dark:bg-brand-500/10 dark:border-brand-500/30 dark:text-brand-300"
      >
        ✍️ {{ $t('Raconter sa vie') }}
      </Link>
      <button
        v-if="canManage"
        @click="openCreate"
        class="inline-flex items-center gap-1.5 px-3 sm:px-3.5 py-1.5 max-sm:min-h-11 rounded-chip bg-white border border-surface-300 text-sm font-medium text-surface-700 hover:bg-surface-50 transition"
        :aria-label="$t('Ajouter un moment')"
      >
        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-width="2" d="M12 4v16m8-8H4" /></svg>
        <span class="hidden sm:inline">{{ $t('Ajouter un moment') }}</span>
      </button>
      </div>
    </div>

    <div v-if="loading" class="text-sm text-surface-500 px-4 sm:px-8">{{ $t('Chargement de la frise…') }}</div>

    <div v-else-if="eventItems.length === 0" class="text-sm text-surface-500 px-4 sm:px-8">
      {{ $t("Aucun événement daté pour l'instant.") }}
      <span v-if="canManage">{{ $t('Ajoutez un moment pour commencer la frise.') }}</span>
    </div>

    <!-- Frise HORIZONTALE : rail + cartes photo, défilement latéral.
         Desktop : flèches de part et d'autre + cliquer-glisser à la souris
         (le glisser ne déclenche pas les clics sur les cartes). -->
    <div v-else class="relative group/rail">
      <button
        v-show="canScrollLeft"
        @click="scrollByCards(-1)"
        class="hidden sm:flex absolute left-2 top-[60px] z-10 w-10 h-10 rounded-full bg-white/90 dark:bg-surface-800/90 shadow-warm-md border border-surface-200 items-center justify-center text-surface-700 hover:bg-white dark:hover:bg-surface-700 transition"
        :title="$t('Reculer dans le temps')"
      >
        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7" /></svg>
      </button>
      <button
        v-show="canScrollRight"
        @click="scrollByCards(1)"
        class="hidden sm:flex absolute right-2 top-[60px] z-10 w-10 h-10 rounded-full bg-white/90 dark:bg-surface-800/90 shadow-warm-md border border-surface-200 items-center justify-center text-surface-700 hover:bg-white dark:hover:bg-surface-700 transition"
        :title="$t('Avancer dans le temps')"
      >
        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7" /></svg>
      </button>

    <div
      ref="railEl"
      class="overflow-x-auto pb-4 select-none sm:cursor-grab"
      :class="{ 'sm:cursor-grabbing': dragging }"
      tabindex="0"
      @scroll.passive="updateScrollState"
      @mousedown="onDragStart"
      @click.capture="onRailClick"
      @keydown.left.prevent="scrollByCards(-1)"
      @keydown.right.prevent="scrollByCards(1)"
    >
      <div class="relative min-w-max px-4 sm:px-8 pt-2">
        <!-- Rail (positionné au niveau des points, sous les cartes photo) -->
        <div class="absolute left-0 right-0 top-[174px] h-0.5 bg-surface-200"></div>

        <ol class="flex items-start gap-5">
          <li v-for="item in eventItems" :key="item._key" :data-moment="momentKey(item)" class="relative w-[230px] shrink-0 flex flex-col items-center scroll-mx-8">
            <!-- Carte photo (ou carte icône pour un moment sans média) ;
                 entourée un instant quand on arrive sur ce moment (?moment=). -->
            <div
              class="relative group w-[230px] h-[150px] rounded-xl overflow-hidden shadow-warm-md transition-shadow duration-500"
              :class="focusedKey && focusedKey === momentKey(item) ? 'ring-4 ring-brand-500 dark:ring-brand-400 ring-offset-2 ring-offset-page' : ''"
            >
              <img
                v-if="thumb(item)"
                :src="thumb(item)"
                class="w-full h-full object-cover"
                :class="{ 'cursor-pointer': item.media }"
                loading="lazy"
                decoding="async"
                @click="playSlideshow"
              />
              <!-- Sans photo de famille : la photo du lieu (Wikipédia /
                   Commons), signalée comme telle. -->
              <template v-else-if="item.place_photo_url">
                <img
                  :src="placeThumb(item.place_photo_url)"
                  class="w-full h-full object-cover cursor-pointer"
                  loading="lazy"
                  decoding="async"
                  alt=""
                  @error="onPlaceThumbError($event, item.place_photo_url)"
                  @click="playSlideshow"
                />
                <span
                  class="absolute bottom-1.5 left-1.5 px-1.5 py-0.5 rounded bg-ink/55 text-snow text-[10.5px] font-medium pointer-events-none"
                  :title="$t('Photo du lieu — Wikimedia Commons')"
                >{{ kindIcon(item.kind) }} {{ $t('Photo du lieu') }}</span>
              </template>
              <div v-else class="w-full h-full flex items-center justify-center bg-brand-50 dark:bg-brand-500/10 text-4xl">
                {{ kindIcon(item.kind) }}
              </div>

              <!-- Cartes automatiques (mariage, naissance, décès) : modifiables
                   aussi — l'union (date, lieu, photo) ou la fiche elle-même. -->
              <div v-if="canManage && !item.life_event_id && (item.union || item.kind === 'birth' || item.kind === 'death')" class="absolute top-2 right-2 flex gap-1 pointer-fine:opacity-0 group-hover:opacity-100 group-focus-within:opacity-100 transition-opacity">
                <button v-if="item.event_media_kind" @click.stop="openEventMedia(item)" class="p-1.5 max-sm:p-2.5 rounded-full bg-white/90 text-surface-600 hover:text-brand-600 shadow-sm" :title="$t('Photos et documents')" :aria-label="$t('Photos et documents')">
                  <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><rect x="3" y="3" width="18" height="18" rx="3" /><path d="M3 16l5-5 4 4 3-3 6 6" /></svg>
                </button>
                <button @click.stop="editAuto(item)" class="p-1.5 max-sm:p-2.5 rounded-full bg-white/90 text-surface-600 hover:text-brand-600 shadow-sm" :title="$t('Modifier')">
                  <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z" /></svg>
                </button>
              </div>

              <!-- Actions gestionnaire sur les moments (au survol) -->
              <div v-if="canManage && item.life_event_id" class="absolute top-2 right-2 flex gap-1 pointer-fine:opacity-0 group-hover:opacity-100 group-focus-within:opacity-100 transition-opacity">
                <button @click.stop="openEdit(item)" class="p-1.5 max-sm:p-2.5 rounded-full bg-white/90 text-surface-600 hover:text-brand-600 shadow-sm" :title="$t('Modifier')">
                  <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z" /></svg>
                </button>
                <button v-if="item.can_delete" @click.stop="removeEvent(item)" class="p-1.5 max-sm:p-2.5 rounded-full bg-white/90 text-surface-600 hover:text-red-500 shadow-sm" :title="$t('Supprimer')">
                  <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6M4 7h16" /></svg>
                </button>
              </div>
            </div>

            <!-- Point sur le rail -->
            <div class="w-3.5 h-3.5 rounded-full bg-white border-[3px] border-brand-500 mt-[10px] mb-2.5" :title="kindLabel(item.kind)"></div>

            <!-- Légende -->
            <div class="flex flex-col items-center gap-0.5 text-center px-1">
              <p class="text-xs font-semibold text-brand-600 dark:text-brand-400">
                {{ formatEventDate(item.date, item.date_precision) }}<span v-if="item.end_date"> → {{ formatEventDate(item.end_date, item.date_precision) }}</span>
              </p>
              <p class="text-sm font-semibold text-surface-900 leading-snug">
                <Link v-if="item.related" :href="`/people/${item.related.id}`" class="hover:text-brand-700">{{ kindIcon(item.kind) }} {{ tr.text(item.title) }}</Link>
                <span v-else>{{ kindIcon(item.kind) }} {{ tr.text(item.title) }}</span>
              </p>
              <p v-if="item.place" class="text-xs text-surface-500">
                {{ item.place }}<span v-if="item.latitude" :title="$t('Lieu géolocalisé')"> 📍</span>
              </p>
              <ClampedText
                v-if="item.description"
                :text="tr.text(item.description)"
                clamp-class="line-clamp-3"
                text-class="text-xs text-surface-500 whitespace-pre-line"
              />
              <Link
                v-if="item.album"
                :href="`/albums/${item.album.id}`"
                class="inline-flex items-center gap-1 max-sm:min-h-9 text-xs font-medium text-brand-600 dark:text-brand-400 hover:underline"
              >
                📁 {{ tr.text(item.album.name) }}
              </Link>
              <!-- Documents du moment (acte, lettre, article…) : leur page s'ouvre -->
              <div v-if="docsOf(item).length" class="flex flex-wrap justify-center gap-1 mt-0.5">
                <Link
                  v-for="d in docsOf(item).slice(0, 3)"
                  :key="d.id"
                  :href="`/media/${d.id}`"
                  class="inline-flex max-w-[210px] items-center gap-1 rounded-chip bg-surface-100 px-2 py-0.5 text-[11px] font-medium text-surface-700 hover:bg-brand-50 hover:text-brand-700 dark:hover:bg-brand-500/15 dark:hover:text-brand-300"
                  :title="documentName(d) || $t('Document')"
                >
                  <span aria-hidden="true">📄</span>
                  <span class="truncate">{{ documentName(d) || $t('Document') }}</span>
                </Link>
                <span v-if="docsOf(item).length > 3" class="text-[11px] text-surface-500">{{ $t('+:count documents', { count: docsOf(item).length - 3 }) }}</span>
              </div>
            </div>
          </li>
        </ol>
      </div>
    </div>

    </div>

    <UnionFormModal
      v-if="unionEditing"
      :person-id="personId"
      :person-name="personName"
      :item="unionEditing"
      @close="unionEditing = null"
      @saved="unionEditing = null; load()"
    />

    <LifeEventFormModal
      v-if="showModal"
      :person-id="personId"
      :event="editing"
      :person-name="personName"
      @close="showModal = false"
      @saved="onSaved"
    />

    <!-- Photos et documents d'une carte Naissance / Décès (acte, faire-part…) -->
    <PhotoPicker
      v-if="eventMediaItem"
      :open="!!eventMediaItem"
      :person-id="personId"
      :person-name="personName"
      :around="eventMediaItem.date"
      :initial="(eventMediaItem.photos || []).map((m) => ({ id: m.id, thumbnail_url: m.thumbnail_url, is_document: isDocument(m), name: documentName(m) }))"
      documents
      @close="eventMediaItem = null"
      @done="saveEventMedia"
    />

    <!-- Diaporama monté au premier lancement (module chargé à la demande) -->
    <component
      :is="storyPlayerComponent"
      v-if="storyPlayerComponent"
      ref="storyPlayer"
      :events="storyEvents"
      :person-name="personName"
    />
  </div>
</template>

<script setup>
import { ref, shallowRef, computed, onMounted, onBeforeUnmount, nextTick, watch, defineAsyncComponent } from 'vue';
import { Link } from '@inertiajs/vue3';
import axios from 'axios';
import TranslateButton from '@/Components/TranslateButton.vue';
import ClampedText from '@/Components/ClampedText.vue';
import { useContentTranslation } from '@/Composables/useContentTranslation';
import { useToast } from '@/Composables/useToast';
import { useConfirm } from '@/Composables/useConfirm';
import { buildStoryEvents, kindIcon, kindLabel, formatEventDate } from '@/utils/lifeStory';
import { requestedMoment, isDocument, mediaImage, documentName } from '@/utils/momentLink';
import { t } from '@/i18n';

// Modale d'un moment et diaporama chargés à la demande : tous deux embarquent
// Leaflet (~45 ko gzip), inutile tant qu'on ne les ouvre pas.
const LifeEventFormModal = defineAsyncComponent(() => import('@/Components/LifeEventFormModal.vue'));
const UnionFormModal = defineAsyncComponent(() => import('@/Components/UnionFormModal.vue'));
const PhotoPicker = defineAsyncComponent(() => import('@/Components/PhotoPicker.vue'));
const storyPlayerComponent = shallowRef(null);

const toast = useToast();
const { confirm } = useConfirm();

const props = defineProps({
  personId: { type: String, required: true },
  personName: { type: String, default: '' },
  canManage: { type: Boolean, default: false },
});
// Naissance / décès : la fiche ouvre son propre formulaire.
const emit = defineEmits(['edit-person']);

const items = ref([]);
// Traduction des moments (titres, descriptions, albums liés), faite à l'avance.
const momentTexts = () => items.value.filter((i) => i.kind !== 'photo').flatMap((i) => [i.title, i.description, i.album?.name]).filter(Boolean);
const tr = useContentTranslation(() => `timeline:${props.personId}`, { source: momentTexts, texts: momentTexts });
const loading = ref(true);
const showModal = ref(false);
const editing = ref(null);
const storyPlayer = ref(null);

const photoItems = computed(() => items.value.filter(i => i.kind === 'photo' && i.media));
const hasPlayable = computed(() => items.value.length > 0);

// La frise horizontale ne montre que les ÉVÉNEMENTS datés (auto + moments) :
// les photos, elles, vivent dans les galeries de la fiche. Les `items` bruts
// (photos comprises) restent utilisés par le diaporama et le sélecteur de
// photo d'un moment.
const eventItems = computed(() =>
  items.value
    .filter(i => i.kind !== 'photo')
    .map((e) => ({
      ...e,
      // Clé stable pour le v-for (la liste est retriée à chaque rechargement).
      _key: `event-${e.life_event_id ?? `${e.kind}-${e.date}`}`,
    }))
    .sort((a, b) => ((a.date || '') < (b.date || '') ? -1 : (a.date || '') > (b.date || '') ? 1 : 0))
);

// Les lieux non encore résolus (géocodage, photo du lieu) le sont en
// arrière-plan : on recharge la frise sans clignoter, quelques fois.
let pendingReloads = 0;
let pendingTimer = null;
const load = async ({ silent = false } = {}) => {
  if (!silent) loading.value = true;
  clearTimeout(pendingTimer);
  try {
    const { data } = await axios.get(`/people/${props.personId}/timeline`);
    items.value = data || [];
    if (items.value.some((i) => i.place_pending) && pendingReloads < 4) {
      pendingReloads += 1;
      pendingTimer = setTimeout(() => load({ silent: true }), 3000 * pendingReloads);
    }
  } catch (e) {
    console.error('Erreur chargement frise:', e);
  } finally {
    loading.value = false;
    if (!silent) focusRequestedMoment();
  }
};

// Arrivée sur un moment précis (?moment=<id>, depuis une photo, la lettre,
// un album…) : la frise défile jusqu'à lui et l'entoure un instant.
// « birth » / « death » visent les cartes Naissance et Décès.
const momentKey = (item) => item.life_event_id || item.event_media_kind || null;
const focusedKey = ref(null);
let momentFocused = false;
let focusTimer = null;
const focusRequestedMoment = async () => {
  if (momentFocused) return;
  momentFocused = true;
  const key = requestedMoment();
  if (!key) return;
  await nextTick();
  const card = [...(railEl.value?.querySelectorAll('[data-moment]') || [])].find((el) => el.dataset.moment === key);
  if (!card) return;
  card.scrollIntoView({ behavior: 'smooth', block: 'center', inline: 'center' });
  focusedKey.value = key;
  focusTimer = setTimeout(() => { focusedKey.value = null; }, 3500);
};

const openCreate = () => { editing.value = null; showModal.value = true; };
const openEdit = (item) => { editing.value = item; showModal.value = true; };
// Carte automatique : un mariage s'édite ici (union), naissance et décès dans la fiche.
const unionEditing = ref(null);
const editAuto = (item) => {
  if (item.union) unionEditing.value = item;
  else emit('edit-person');
};
const onSaved = () => { showModal.value = false; load(); };

// Cartes Naissance / Décès : leurs photos et documents (acte, faire-part, tombe…).
const eventMediaItem = ref(null);
const openEventMedia = (item) => { eventMediaItem.value = item; };
const saveEventMedia = async (selected) => {
  const item = eventMediaItem.value;
  eventMediaItem.value = null;
  if (!item) return;
  try {
    await axios.put(`/people/${props.personId}/event-media/${item.event_media_kind}`, { photos: selected.map((m) => m.id) });
    load();
  } catch (error) {
    toast.error(error.response?.data?.message || t('Impossible d’enregistrer les photos.'));
  }
};

const removeEvent = async (item) => {
  const ok = await confirm({
    title: t('Supprimer ce moment'),
    message: t('Ce moment sera définitivement supprimé de la frise.'),
    confirmLabel: t('Supprimer'),
    danger: true,
  });
  if (!ok) return;
  try {
    await axios.delete(`/life-events/${item.life_event_id}`);
    load();
  } catch (e) {
    toast.error(e.response?.data?.message || t('Impossible de supprimer ce moment.'));
  }
};

const playSlideshow = async () => {
  if (!storyEvents.value.length) return;
  if (!storyPlayerComponent.value) {
    try {
      storyPlayerComponent.value = (await import('@/Components/LifeStoryPlayer.vue')).default;
    } catch (e) {
      console.error('Chargement du diaporama impossible :', e);
      toast.error(t('Impossible de lancer le diaporama. Vérifiez votre connexion et réessayez.'));
      return;
    }
    // Le composant doit être monté (ref posée) avant d'appeler start().
    await nextTick();
  }
  storyPlayer.value?.start();
};

// Le bouton « Diaporama de sa vie » vit dans l'en-tête de la fiche personne.
// Tuto de la fiche : la frise est-elle chargée, combien de moments compte-t-elle ?
defineExpose({ play: playSlideshow, hasPlayable, isLoaded: () => !loading.value, eventsCount: () => eventItems.value.length });

// Chapitres du récit de vie (logique partagée avec la télévision).
const storyEvents = computed(() => buildStoryEvents(items.value));

// Image de la carte : photo du moment, sinon la première de sa galerie ou
// de son album, sinon le portrait de la personne liée (mariage, enfant).
// Un document sans aperçu (PDF pas encore lu) n'a pas d'image : on passe au suivant.
const thumb = (item) => {
  for (const m of [item.media, ...(item.photos || []), ...(item.album?.media || [])]) {
    const src = mediaImage(m);
    if (src) return src;
  }
  return item.related?.avatar_url || null;
};

// Documents rattachés au moment (galerie, ou illustration).
const docsOf = (item) => {
  const list = [item.media, ...(item.photos || [])].filter(isDocument);
  return list.filter((m, i) => list.findIndex((o) => o.id === m.id) === i);
};

// Photo du lieu : la vignette Commons de 500 px suffit à la carte (l'URL
// reçue est celle de 1280 px, pour le récit de vie) ; repli sur celle-ci si
// Commons ne sert pas cette taille.
const placeThumb = (url) => url.replace('/1280px-', '/500px-');
const onPlaceThumbError = (event, url) => {
  if (event.target.src !== url) event.target.src = url;
};



// Wrapper autour du formatteur partagé : le formatteur renvoie '' pour une
// date invalide, ici on conserve l'ancien comportement (afficher la string
// brute, ex. « vers 1950 »).


// --- Navigation desktop du rail : flèches + cliquer-glisser ---------------
const railEl = ref(null);
const canScrollLeft = ref(false);
const canScrollRight = ref(false);
const dragging = ref(false);
const CARD_STEP = 235; // largeur d'une carte (230) + écart

const updateScrollState = () => {
  const el = railEl.value;
  if (!el) return;
  canScrollLeft.value = el.scrollLeft > 4;
  canScrollRight.value = el.scrollLeft + el.clientWidth < el.scrollWidth - 4;
};

const scrollByCards = (n) => {
  railEl.value?.scrollBy({ left: n * CARD_STEP * 2, behavior: 'smooth' });
};

// Glisser à la souris : on mémorise le point de départ, on déplace le
// scroll au mouvement, et on avale le clic qui suit un vrai déplacement.
let dragStartX = 0;
let dragStartScroll = 0;
let dragMoved = false;
const onDragStart = (e) => {
  if (e.button !== 0 || !railEl.value) return;
  dragging.value = true;
  dragMoved = false;
  dragStartX = e.pageX;
  dragStartScroll = railEl.value.scrollLeft;
  window.addEventListener('mousemove', onDragMove);
  window.addEventListener('mouseup', onDragEnd, { once: true });
};
const onDragMove = (e) => {
  const dx = e.pageX - dragStartX;
  if (Math.abs(dx) > 5) dragMoved = true;
  railEl.value.scrollLeft = dragStartScroll - dx;
};
const onDragEnd = () => {
  dragging.value = false;
  window.removeEventListener('mousemove', onDragMove);
};
const onRailClick = (e) => {
  if (dragMoved) {
    e.stopPropagation();
    e.preventDefault();
    dragMoved = false;
  }
};

// Après chargement, l'état des flèches dépend de la largeur réelle.
watch(eventItems, () => nextTick(updateScrollState));
onMounted(() => {
  load();
  window.addEventListener('resize', updateScrollState);
});
onBeforeUnmount(() => {
  clearTimeout(pendingTimer);
  clearTimeout(focusTimer);
  window.removeEventListener('resize', updateScrollState);
  window.removeEventListener('mousemove', onDragMove);
});
</script>
