<template>
  <!-- Du plus courant (la famille) au plus ouvert (lien public). -->
  <div class="px-6 py-2">

    <!-- Erreur d'action de partage -->
    <div v-if="errorMessage" class="mb-3 px-3 py-2 text-sm text-red-700 dark:text-red-300 bg-red-50 dark:bg-red-500/10 rounded-lg flex items-start justify-between gap-2">
      <span>{{ errorMessage }}</span>
      <button type="button" class="text-red-500 hover:text-red-700 dark:hover:text-red-200" @click="errorMessage = null">✕</button>
    </div>

    <!-- Partage avec un cercle entier (membres actuels et futurs) -->
    <div v-if="circlesShared.length || circlesAvailable.length || circlesRequested.length" class="py-4">
      <p class="text-sm font-medium text-surface-700 mb-2">{{ $t('Cercles') }}</p>
      <p class="text-xs text-surface-500 mb-3">
        {{ $t('Tous les membres du cercle voient l\'album, y compris ceux qui le rejoindront plus tard.') }}
      </p>
      <div class="flex flex-wrap gap-2">
        <span
          v-for="c in circlesShared"
          :key="c.id"
          class="inline-flex items-center gap-1.5 h-9 pl-2 pr-1.5 rounded-chip text-sm font-semibold border"
          :class="c.kind === 'friends' ? 'border-teal-300 bg-teal-50 text-teal-800 dark:bg-teal-500/10 dark:text-teal-200' : 'border-amber-300 bg-amber-50 text-amber-800 dark:bg-amber-500/10 dark:text-amber-200'"
        >
          <CircleKindIcon :kind="c.kind" class="w-4 h-4" />
          {{ c.name }}
          <button
            v-if="c.can_revoke"
            type="button"
            class="w-8 h-8 rounded-full hover:bg-black/10"
            :aria-label="$t('Ne plus partager avec :name', { name: c.name })"
            @click="unshareCircle(c)"
          >×</button>
        </span>
        <button
          v-for="c in circlesAvailable"
          :key="c.id"
          type="button"
          class="inline-flex items-center gap-1.5 h-9 px-3 rounded-chip text-sm font-semibold border border-dashed border-surface-300 text-surface-600 hover:border-surface-400 hover:text-surface-900"
          @click="shareCircle(c)"
        >
          <svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M12 5v14M5 12h14" /></svg>
          {{ c.name }}
        </button>
        <!-- Demandé au propriétaire (album d'une autre famille) -->
        <span
          v-for="c in circlesRequested"
          :key="c.id"
          class="inline-flex items-center gap-1.5 h-9 pl-3 pr-1.5 rounded-chip text-sm border border-dashed border-surface-300 text-surface-500"
        >
          {{ $t(':name · demande envoyée', { name: c.name }) }}
          <button
            type="button"
            class="h-6 px-2 rounded-chip text-xs font-semibold text-brand-700 dark:text-brand-400 hover:bg-black/5"
            @click="cancelCircleRequest(c)"
          >{{ $t('Annuler') }}</button>
        </span>
      </div>
      <!-- Cercle d'amis : y ajouter les personnes reconnues sur l'album -->
      <div v-if="joining" class="mt-3 border-l-2 border-brand-500 pl-3 space-y-2">
        <p class="text-sm font-medium text-surface-900">{{ $tc(':count personne de cet album n’est pas dans « :name ». L’ajouter ?|:count personnes de cet album ne sont pas dans « :name ». Lesquelles ajouter ?', joining.people.length, { name: joining.circle.name }) }}</p>
        <p class="text-xs text-surface-500">{{ $t('Les membres du cercle verront leur fiche, et le « Qui est-ce ? » pourra les proposer.') }}</p>
        <ul class="max-h-56 overflow-y-auto">
          <li v-for="p in joining.people" :key="p.id">
            <label class="flex items-center gap-3 min-h-10 cursor-pointer text-sm text-surface-900">
              <input v-model="joinIds" type="checkbox" :value="p.id" class="w-5 h-5 rounded-sm border-surface-300" />
              <span class="flex-1 min-w-0 truncate">{{ p.name }}</span>
              <span class="text-xs text-surface-500 tabular-nums">{{ $tc(':count photo|:count photos', p.photos) }}</span>
            </label>
          </li>
        </ul>
        <div class="flex flex-wrap gap-2">
          <button type="button" class="btn-primary btn-sm" :disabled="!joinIds.length || joinBusy" @click="joinPeople">{{ $t('Ajouter au cercle') }}</button>
          <button type="button" class="btn-ghost btn-sm" @click="joinIds = joinIds.length === joining.people.length ? [] : joining.people.map((p) => p.id)">{{ joinIds.length === joining.people.length ? $t('Tout décocher') : $t('Tout cocher') }}</button>
          <button type="button" class="btn-ghost btn-sm" @click="joining = null">{{ $t('Pas maintenant') }}</button>
        </div>
      </div>
      <template v-else>
        <button v-for="c in circlesShared.filter((x) => x.kind === 'friends')" :key="`j${c.id}`" type="button" class="mt-2 block min-h-10 text-left text-sm font-medium text-brand-700 underline underline-offset-2" @click="askPeople(c, true)">
          {{ $t('Ajouter à « :name » des personnes de l’album', { name: c.name }) }}
        </button>
      </template>
      <p v-if="circleNotice" class="mt-2 text-xs text-surface-600">{{ circleNotice }}</p>
    </div>

    <!-- Partage vivant avec une branche de l'arbre (propriétaire) -->
    <div v-if="isOwner" class="py-4 border-t border-surface-200">
      <p class="text-sm font-medium text-surface-700 mb-2">{{ $t('Branche de la famille') }}</p>
      <p class="text-xs text-surface-500 mb-3">
        {{ $t('Tous les descendants d’une personne (et leurs conjoints) voient l’album, même ceux qui n’apparaissent pas sur les photos.') }}
      </p>
      <div v-if="branches.length" class="flex flex-wrap gap-2 mb-3">
        <span
          v-for="b in branches"
          :key="b.id"
          class="inline-flex items-center gap-1.5 min-h-9 py-1 pl-3 pr-1.5 rounded-2xl text-sm font-semibold border border-amber-300 bg-amber-50 text-amber-800 dark:bg-amber-500/10 dark:text-amber-200"
        >
          {{ $t('Branche de :name', { name: b.person.name }) }}<span v-if="b.include_spouses" class="font-normal">{{ $t(' + conjoints') }}</span>
          <button type="button" class="w-8 h-8 rounded-full hover:bg-black/10" :aria-label="$t('Ne plus partager avec la branche de :name', { name: b.person.name })" @click="removeBranch(b)">×</button>
        </span>
      </div>
      <div v-if="addingBranch" class="space-y-3">
        <BranchSharePicker v-model="branchChoice" />
        <div class="flex gap-2">
          <button type="button" class="btn-primary text-sm" :disabled="!branchChoice.person || savingBranch" @click="addBranch">{{ $t('Partager avec cette branche') }}</button>
          <button type="button" class="btn-secondary text-sm" @click="addingBranch = false">{{ $t('Annuler') }}</button>
        </div>
      </div>
      <button
        v-else
        type="button"
        class="inline-flex items-center gap-1.5 h-9 px-3 rounded-chip text-sm font-semibold border border-dashed border-surface-300 text-surface-600 hover:border-surface-400 hover:text-surface-900"
        @click="addingBranch = true"
      >
        <svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M12 5v14M5 12h14" /></svg>
        {{ $t('Une branche') }}
      </button>
    </div>

    <!-- Album ouvert aux contributions (propriétaire) -->
    <div v-if="isOwner" class="py-4 border-t border-surface-200">
      <p class="text-sm font-medium text-surface-700 mb-2">{{ $t('Contributions') }}</p>
      <label class="flex items-start gap-3 rounded-xl border border-surface-200 px-3 py-2.5 cursor-pointer hover:bg-surface-50">
        <input
          type="checkbox"
          class="mt-0.5 h-4 w-4 rounded border-surface-300 text-brand-600 focus:ring-brand-500"
          :checked="openToContributions"
          :disabled="savingContributions"
          @change="toggleContributions($event.target.checked)"
        />
        <span class="text-sm">
          <span class="font-medium text-surface-900">{{ $t('Tous ceux qui voient cet album peuvent y ajouter des photos et documents') }}</span>
          <span class="block text-xs text-surface-500 mt-0.5">{{ $t('Chacun n’ajoute que ses propres photos et ne retire que ce qu’il a ajouté. Le nom, la couverture et le partage restent à vous.') }}</span>
        </span>
      </label>
    </div>

    <!-- Accès par compte (partage restreint + délégation) -->
    <div class="py-4 border-t border-surface-200">
      <p class="text-sm font-medium text-surface-700 mb-2">{{ $t('Personnes ayant accès') }}</p>
      <p class="text-xs text-surface-500 mb-3">
        {{ $t('Donnez accès à des membres précis (ils pourront le repartager, mais pas le rendre public).') }}
      </p>

      <!-- Recherche / ajout -->
      <div class="relative mb-3">
        <input
          v-model="search"
          type="text"
          :placeholder="$t('Ajouter un membre (nom ou email)…')"
          :aria-label="$t('Ajouter un membre (nom ou email)…')"
          class="w-full px-3 py-2 text-sm border border-surface-300 rounded-lg focus:ring-brand-500 focus:border-brand-500"
          @input="searchCandidates"
        />
        <div
          v-if="candidates.length"
          class="absolute z-10 mt-1 w-full bg-white border border-surface-200 rounded-lg shadow-sm max-h-48 overflow-y-auto"
        >
          <button
            v-for="c in candidates"
            :key="c.id"
            type="button"
            class="w-full px-3 py-2 text-left text-sm hover:bg-brand-50 flex flex-col"
            @click="grant(c)"
          >
            <span class="text-surface-900">{{ c.name }}</span>
            <span class="text-xs text-surface-500">{{ c.email }}</span>
          </button>
        </div>
      </div>

      <!-- Réglage permanent : l'album entier pour toute personne identifiée dedans -->
      <label class="mb-3 flex items-start gap-3 rounded-xl border border-surface-200 px-3 py-2.5 cursor-pointer hover:bg-surface-50">
        <input
          type="checkbox"
          class="mt-0.5 h-4 w-4 rounded border-surface-300 text-brand-600 focus:ring-brand-500"
          :checked="shareWithTagged"
          :disabled="savingShareWithTagged"
          @change="toggleShareWithTagged($event.target.checked)"
        />
        <span class="text-sm">
          <span class="font-medium text-surface-900">{{ $t('Partager tout l\'album avec les personnes identifiées dedans') }}</span>
          <span class="block text-xs text-surface-500 mt-0.5">{{ $t('Y compris celles identifiées plus tard. Une association automatique non vérifiée ne suffit pas.') }}</span>
        </span>
      </label>

      <!-- Identifiées sur des photos mais sans l'album : l'ouvrir d'un coup -->
      <div
        v-if="taggedCount > 0 && !shareWithTagged"
        class="mb-3 rounded-xl border border-brand-200 bg-brand-50 dark:border-brand-500/30 dark:bg-brand-500/10 px-3 py-2.5 flex flex-wrap items-center gap-2"
      >
        <p class="flex-1 min-w-[12rem] text-sm text-surface-800">
          {{ $tc(':count personne identifiée sur les photos ne voit que ses photos.|:count personnes identifiées sur les photos ne voient que leurs photos.', taggedCount) }}
        </p>
        <button
          type="button"
          class="px-3 py-1.5 rounded-lg bg-action text-white text-sm font-semibold hover:bg-action-hover disabled:opacity-50"
          :disabled="grantingTagged"
          @click="grantTagged"
        >
          {{ grantingTagged ? $t('Partage…') : $tc('Lui donner accès|Donner accès aux :count', taggedCount) }}
        </button>
      </div>

      <!-- Liste des accès -->
      <ul class="space-y-1">
        <li
          v-for="a in accesses"
          :key="a.user_id"
          class="flex items-center justify-between text-sm py-1"
        >
          <span class="flex flex-col">
            <span class="text-surface-900">{{ a.name }}</span>
            <span class="text-xs text-surface-500">{{ originLabel(a) }}</span>
          </span>
          <button
            v-if="a.origin === 'granted'"
            type="button"
            class="min-h-10 px-2 text-sm text-red-600 dark:text-red-400 hover:text-red-800 dark:hover:text-red-200"
            @click="revoke(a)"
          >
            {{ $t('Retirer') }}
          </button>
          <button
            v-else-if="a.origin === 'tagged'"
            type="button"
            class="min-h-10 px-2 text-sm font-semibold text-brand-700 dark:text-brand-400 hover:underline"
            @click="grant({ id: a.user_id })"
          >
            {{ $t('Donner accès') }}
          </button>
          <span v-else class="text-xs text-surface-400">
            {{ a.origin === 'owner' ? $t('Propriétaire') : (a.origin === 'tagged_shared' ? $t('Identifié·e') : $t('Cercle')) }}
          </span>
        </li>
      </ul>
    </div>

    <!-- Share Link Section (lien anonyme — propriétaire uniquement) -->
    <div v-if="isOwner" class="py-4 border-t border-surface-200">
      <p class="text-sm font-medium text-surface-700 mb-2">{{ $t('Lien public') }}</p>
      <p class="text-xs text-surface-500 mb-3">
        {{ $t('Toute personne qui a ce lien voit l’album, même sans compte. À réserver aux proches qui n’ont pas MemoryLane.') }}
      </p>

      <div v-if="shareUrl" class="space-y-3">
        <!-- Share URL Display -->
        <div class="flex items-center gap-2">
          <input
            type="text"
            :value="shareUrl"
            readonly
            class="flex-1 px-3 py-2 text-sm border border-surface-300 rounded-lg bg-surface-50"
          />
          <button
            type="button"
            class="px-4 py-2 text-sm font-medium text-brand-600 bg-brand-50 rounded-lg hover:bg-brand-100 focus:outline-hidden focus:ring-2 focus:ring-brand-500"
            @click="copyLink"
          >
            {{ copied ? $t('Copié !') : $t('Copier') }}
          </button>
        </div>

        <!-- Revoke Button -->
        <button
          type="button"
          class="text-sm text-red-600 dark:text-red-400 hover:text-red-800 dark:hover:text-red-200"
          @click="revokeLink"
        >
          {{ $t('Révoquer le lien') }}
        </button>
      </div>

      <div v-else>
        <button
          type="button"
          class="btn-secondary"
          :disabled="generating"
          @click="generateLink"
        >
          <svg
            v-if="generating"
            class="animate-spin -ml-1 mr-2 h-4 w-4 "
            fill="none"
            viewBox="0 0 24 24"
          >
            <circle
              class="opacity-25"
              cx="12"
              cy="12"
              r="10"
              stroke="currentColor"
              stroke-width="4"
            />
            <path
              class="opacity-75"
              fill="currentColor"
              d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"
            />
          </svg>
          <svg
            v-else
            class="-ml-1 mr-2 h-4 w-4"
            fill="none"
            stroke="currentColor"
            viewBox="0 0 24 24"
          >
            <path
              stroke-linecap="round"
              stroke-linejoin="round"
              stroke-width="2"
              d="M13.828 10.172a4 4 0 00-5.656 0l-4 4a4 4 0 105.656 5.656l1.102-1.101m-.758-4.899a4 4 0 005.656 0l4-4a4 4 0 00-5.656-5.656l-1.1 1.1"
            />
          </svg>
          {{ $t('Générer un lien') }}
        </button>
      </div>
    </div>
  </div>
</template>

<script setup>
import { ref, computed, onMounted, onUnmounted } from 'vue';
import { useToast } from '@/Composables/useToast';
import CircleKindIcon from '@/Components/CircleKindIcon.vue';
import BranchSharePicker from '@/Components/BranchSharePicker.vue';
import axios from 'axios';
import { useConfirm } from '@/Composables/useConfirm';
import { t, tc } from '@/i18n';

const props = defineProps({
  album: {
    type: Object,
    required: true,
  },
  // Le toggle public et le lien anonyme sont réservés au propriétaire ;
  // les délégués ne voient que la gestion des accès.
  isOwner: {
    type: Boolean,
    default: true,
  },
});

const emit = defineEmits(['updated']);
const { confirm } = useConfirm();
const toast = useToast();

const shareUrl = ref(props.album.share_url);
const copied = ref(false);
const generating = ref(false);
const errorMessage = ref(null);

// Accès par compte (partage restreint)
const accesses = ref([]);
const search = ref('');
const candidates = ref([]);
let searchTimer = null;

// ---- Branches de l'arbre (partage vivant) ----
const branches = ref([]);
const addingBranch = ref(false);
const savingBranch = ref(false);
const branchChoice = ref({ person: null, includeSpouses: true });
const loadBranches = async () => {
  if (!props.isOwner) return;
  try {
    const { data } = await axios.get(`/albums/${props.album.id}/branches`);
    branches.value = data.shares;
  } catch (e) {
    console.error('Failed to load branches:', e);
  }
};
const addBranch = async () => {
  savingBranch.value = true;
  try {
    const { data } = await axios.post(`/albums/${props.album.id}/branches`, { person_id: branchChoice.value.person.id, include_spouses: branchChoice.value.includeSpouses });
    branches.value = data.shares;
    addingBranch.value = false;
    branchChoice.value = { person: null, includeSpouses: true };
    emit('updated');
  } catch (e) {
    errorMessage.value = e.response?.data?.message || t('Le partage n’a pas pu être enregistré.');
  } finally {
    savingBranch.value = false;
  }
};
const removeBranch = async (b) => {
  try {
    await axios.delete(`/branch-shares/${b.id}`);
    branches.value = branches.value.filter((x) => x.id !== b.id);
    emit('updated');
  } catch (e) {
    errorMessage.value = e.response?.data?.message || t('Le partage n’a pas pu être retiré.');
  }
};

// ---- Cercles ----
const circlesShared = ref([]);
const circlesAvailable = ref([]);
const circlesRequested = ref([]);
const circleNotice = ref(null);

const applyCircles = (data) => {
  circlesShared.value = data.shared;
  circlesAvailable.value = data.available;
  circlesRequested.value = data.requested || [];
};

const cancelCircleRequest = async (c) => {
  try {
    await axios.delete(`/album-share-requests/${c.request_id}`);
    circleNotice.value = null;
    await loadCircles();
  } catch (e) {
    errorMessage.value = e.response?.data?.message || t('Impossible de partager avec ce cercle.');
  }
};

const loadCircles = async () => {
  try {
    const { data } = await axios.get(`/albums/${props.album.id}/circles`);
    applyCircles(data);
  } catch (e) {
    console.error('Failed to load circles:', e);
  }
};

const shareCircle = async (c) => {
  try {
    const { data } = await axios.post(`/albums/${props.album.id}/circles`, { household_id: c.id });
    applyCircles(data);
    circleNotice.value = data.request_sent ? data.message : null;
    emit('updated');
    if (c.kind === 'friends' && !data.request_sent) await askPeople(c);
  } catch (e) {
    errorMessage.value = e.response?.data?.message || t('Impossible de partager avec ce cercle.');
  }
};

// Personnes reconnues sur l'album, absentes du cercle d'amis : rien n'est
// coché d'avance (ajouter une fiche la montre à tout le groupe).
const joining = ref(null); // { circle, people }
const joinIds = ref([]);
const joinBusy = ref(false);
const askPeople = async (circle, asked = false) => {
  circleNotice.value = null;
  try {
    const { data } = await axios.get(`/albums/${props.album.id}/circles/${circle.id}/people`);
    joinIds.value = [];
    joining.value = data.people.length ? { circle, people: data.people } : null;
    if (asked && !data.people.length) circleNotice.value = t('Toutes les personnes reconnues sur l’album sont déjà dans ce cercle.');
  } catch (e) {
    // Pas le droit d'y ajouter quelqu'un : le partage, lui, est fait.
    if (asked) errorMessage.value = e.response?.data?.message || t('Vous ne pouvez pas ajouter de fiche à ce cercle.');
  }
};
const joinPeople = async () => {
  joinBusy.value = true;
  let done = 0;
  try {
    for (const id of joinIds.value) {
      await axios.post(`/people/${id}/circles`, { household_id: joining.value.circle.id });
      done++;
    }
    joining.value = null;
  } catch (e) {
    errorMessage.value = e.response?.data?.message || t("Impossible d'ajouter la fiche à ce cercle.");
    const added = new Set(joinIds.value.slice(0, done));
    joining.value = { ...joining.value, people: joining.value.people.filter((p) => !added.has(p.id)) };
    joinIds.value = joinIds.value.filter((id) => !added.has(id));
  } finally {
    joinBusy.value = false;
    if (done) toast.success(tc(':count personne ajoutée au cercle.|:count personnes ajoutées au cercle.', done));
  }
};

const unshareCircle = async (c) => {
  if (joining.value?.circle.id === c.id) joining.value = null;
  try {
    const { data } = await axios.delete(`/albums/${props.album.id}/circles/${c.id}`);
    applyCircles(data);
    emit('updated');
  } catch (e) {
    errorMessage.value = e.response?.data?.message || t('Impossible de retirer ce cercle.');
  }
};

const loadAccesses = async () => {
  try {
    const { data } = await axios.get(`/albums/${props.album.id}/access`);
    accesses.value = data;
  } catch (e) {
    console.error('Failed to load access list:', e);
  }
};

const searchCandidates = () => {
  clearTimeout(searchTimer);
  const q = search.value.trim();
  if (q.length < 2) {
    candidates.value = [];
    return;
  }
  searchTimer = setTimeout(async () => {
    try {
      const { data } = await axios.get(`/albums/${props.album.id}/access/candidates`, { params: { q } });
      candidates.value = data;
    } catch (e) {
      console.error('Candidate search failed:', e);
    }
  }, 250);
};

const grant = async (candidate) => {
  try {
    await axios.post(`/albums/${props.album.id}/access`, { user_id: candidate.id });
    search.value = '';
    candidates.value = [];
    await loadAccesses();
    emit('updated');
  } catch (e) {
    errorMessage.value = e.response?.data?.message || t("Impossible d'ajouter cet accès.");
  }
};

const revoke = async (access) => {
  try {
    await axios.delete(`/albums/${props.album.id}/access`, { data: { user_id: access.user_id } });
    await loadAccesses();
    emit('updated');
  } catch (e) {
    errorMessage.value = e.response?.data?.message || t('Impossible de retirer cet accès.');
  }
};

// Identifiées sur des photos, sans l'album entier.
const taggedCount = computed(() => accesses.value.filter((a) => a.origin === 'tagged').length);
const grantingTagged = ref(false);
const grantTagged = async () => {
  grantingTagged.value = true;
  try {
    const { data } = await axios.post(`/albums/${props.album.id}/access/tagged`);
    toast.success(data.message);
    await loadAccesses();
    emit('updated');
  } catch (e) {
    errorMessage.value = e.response?.data?.message || t('Impossible de partager avec les personnes identifiées.');
  } finally {
    grantingTagged.value = false;
  }
};

const openToContributions = ref(!!props.album.open_to_contributions);
const savingContributions = ref(false);
const toggleContributions = async (enabled) => {
  savingContributions.value = true;
  errorMessage.value = null;
  try {
    const { data } = await axios.put(`/albums/${props.album.id}/contributions`, { enabled });
    openToContributions.value = data.open_to_contributions;
    toast.success(data.message);
  } catch (e) {
    errorMessage.value = e.response?.data?.message || t('Impossible de modifier ce réglage.');
  } finally {
    savingContributions.value = false;
  }
};

const shareWithTagged = ref(!!props.album.share_with_tagged);
const savingShareWithTagged = ref(false);
const toggleShareWithTagged = async (enabled) => {
  savingShareWithTagged.value = true;
  errorMessage.value = null;
  try {
    const { data } = await axios.put(`/albums/${props.album.id}/share-with-tagged`, { enabled });
    shareWithTagged.value = data.share_with_tagged;
    await loadAccesses();
  } catch (e) {
    errorMessage.value = e.response?.data?.message || t('Impossible de modifier ce réglage.');
  } finally {
    savingShareWithTagged.value = false;
  }
};

const originLabel = (a) => {
  if (a.origin === 'owner') return t('Propriétaire');
  if (a.origin === 'tagged') return t('Voit seulement les photos où il apparaît');
  if (a.origin === 'circle') return t('Voit l\'album via un cercle');
  if (a.origin === 'tagged_shared') return t('Voit tout l\'album (identifié·e sur une photo)');
  return a.granted_by ? t('Ajouté par :name', { name: a.granted_by }) : t('Ajouté');
};

onMounted(() => {
  loadAccesses();
  loadCircles();
  loadBranches();
});
onUnmounted(() => clearTimeout(searchTimer));

const generateLink = async () => {
  generating.value = true;
  try {
    const response = await axios.post(`/albums/${props.album.id}/share`);
    shareUrl.value = response.data.share_url;
    emit('updated');
  } catch (error) {
    errorMessage.value = error.response?.data?.message || t('Impossible de générer le lien de partage.');
  } finally {
    generating.value = false;
  }
};

const revokeLink = async () => {
  const ok = await confirm({
    title: t('Révoquer le lien de partage'),
    message: t("Les personnes ayant le lien ne pourront plus accéder à l'album."),
    confirmLabel: t('Révoquer'),
    danger: true,
  });
  if (!ok) return;
  try {
    await axios.delete(`/albums/${props.album.id}/share`);
    shareUrl.value = null;
    emit('updated');
  } catch (error) {
    errorMessage.value = error.response?.data?.message || t('Impossible de révoquer le lien de partage.');
  }
};

const copyLink = async () => {
  try {
    await navigator.clipboard.writeText(shareUrl.value);
    copied.value = true;
    setTimeout(() => {
      copied.value = false;
    }, 2000);
  } catch (error) {
    console.error('Failed to copy link:', error);
  }
};
</script>
