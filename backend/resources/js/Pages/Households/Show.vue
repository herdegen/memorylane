<template>
  <Head :title="household.name" />
  <AppLayout>
    <div class="py-4 sm:py-12">
      <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
        <Link href="/households" class="inline-flex items-center text-sm text-surface-500 hover:text-surface-700 min-h-10 mb-2 sm:mb-6">
          <svg class="w-4 h-4 mr-1" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7" />
          </svg>
          {{ $t('Retour aux cercles') }}
        </Link>

        <div class="bg-white rounded-lg shadow-md p-4 sm:p-6 mb-6 flex flex-col sm:flex-row sm:items-start sm:justify-between gap-3 sm:gap-4">
          <div>
            <div class="flex items-center gap-2">
              <h1 class="font-display text-2xl font-semibold text-surface-900">{{ household.name }}</h1>
              <span
                class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-xs font-semibold"
                :class="household.kind === 'friends' ? 'bg-teal-100 text-teal-700 dark:bg-teal-500/15 dark:text-teal-300' : 'bg-amber-100 text-amber-700 dark:bg-amber-500/15 dark:text-amber-300'"
              >
                <CircleKindIcon :kind="household.kind" class="w-3.5 h-3.5" />
                {{ KIND_LABELS[household.kind] }}
              </span>
            </div>
            <p class="mt-1 text-sm text-surface-500">{{ $tc(':count membre|:count membres', members.length) }}</p>
          </div>
          <div class="flex flex-wrap items-center gap-1 -ml-3 sm:ml-0">
            <button
              v-if="household.is_member"
              @click="leaveHousehold"
              class="inline-flex items-center px-3 py-1.5 text-sm font-medium text-surface-700 hover:text-surface-900"
            >
              {{ $t('Quitter le cercle') }}
            </button>
            <button
              v-if="household.can_manage && household.kind === 'family' && !household.closes_on"
              @click="requestClosure"
              class="inline-flex items-center px-3 py-1.5 text-sm font-medium text-red-600 dark:text-red-400 hover:text-red-800 dark:hover:text-red-200"
            >
              {{ $t('Fermer la famille…') }}
            </button>
            <button
              v-else-if="household.can_manage && household.kind !== 'family'"
              @click="destroyHousehold"
              class="inline-flex items-center px-3 py-1.5 text-sm font-medium text-red-600 dark:text-red-400 hover:text-red-800 dark:hover:text-red-200"
            >
              {{ $t('Supprimer le cercle') }}
            </button>
          </div>
        </div>

        <!-- Fermeture demandée : la date, reprendre ou annuler, exporter ses photos -->
        <div v-if="household.closes_on" class="mb-6 rounded-2xl border border-red-200 bg-red-50 dark:bg-red-500/10 dark:border-red-500/30 p-5 space-y-3" role="status">
          <p class="font-semibold text-surface-900">
            {{ $t('Cette famille fermera le :date (demande de :name).', { date: formatDate(household.closes_on), name: household.closure_by ?? '?' }) }}
          </p>
          <p class="text-sm text-surface-700">{{ $t('Un membre peut la reprendre d’ici là : il en devient responsable et elle continue. Sinon, chacun garde son compte et ses photos ; les fiches communes restent dans les autres familles.') }}</p>
          <div class="flex flex-wrap items-center gap-3">
            <button v-if="household.is_member && !household.is_manager" type="button" class="btn-primary btn-sm" @click="takeOver">{{ $t('Reprendre la famille') }}</button>
            <button v-if="household.can_manage" type="button" class="btn-secondary btn-sm" @click="cancelClosure">{{ $t('Annuler la fermeture') }}</button>
            <ExportMediaButton v-if="household.is_member" />
          </div>
        </div>

        <!-- Nouvelle famille presque vide : pour bien démarrer -->
        <div v-if="household.kind === 'family' && household.is_member && !household.closes_on && household.family_people !== null && household.family_people < 10" class="mb-6 rounded-2xl border border-brand-200 bg-brand-50 p-5">
          <h2 class="font-display text-lg font-semibold text-surface-900">{{ $t('Pour bien démarrer') }}</h2>
          <p class="mt-1 text-sm text-surface-600">{{ tc('La famille compte :count fiche. Trois façons de la faire grandir :|La famille compte :count fiches. Trois façons de la faire grandir :', household.family_people, { count: household.family_people }) }}</p>
          <div class="mt-4 grid gap-3 sm:grid-cols-3">
            <button v-if="household.can_invite" type="button" class="rounded-xl border border-surface-200 bg-white p-4 text-left hover:border-brand-300" @click="showShareBranch = true">
              <span class="block text-xl" aria-hidden="true">🌳</span>
              <span class="mt-1 block font-semibold text-surface-900">{{ $t('Reprendre une branche') }}</span>
              <span class="block text-sm text-surface-600">{{ $t('Des personnes de vos autres familles : une fiche, ses descendants ou ses ancêtres.') }}</span>
            </button>
            <a href="#membres" class="rounded-xl border border-surface-200 bg-white p-4 text-left hover:border-brand-300">
              <span class="block text-xl" aria-hidden="true">✉️</span>
              <span class="mt-1 block font-semibold text-surface-900">{{ $t('Inviter des proches') }}</span>
              <span class="block text-sm text-surface-600">{{ $t('Un compte existant ci-dessous, ou par e-mail depuis la fiche de la personne.') }}</span>
            </a>
            <button type="button" class="rounded-xl border border-surface-200 bg-white p-4 text-left hover:border-brand-300" @click="openFamily">
              <span class="block text-xl" aria-hidden="true">👪</span>
              <span class="mt-1 block font-semibold text-surface-900">{{ household.is_current ? $t('Compléter l’arbre') : $t('Aller dans cette famille') }}</span>
              <span class="block text-sm text-surface-600">{{ $t('Ajouter des personnes, des liens, des souvenirs.') }}</span>
            </button>
          </div>
        </div>
        <ShareBranchModal
          v-if="showShareBranch"
          :families="[{ id: household.id, name: household.name }]"
          @close="showShareBranch = false"
          @shared="router.reload({ preserveScroll: true })"
        />

        <!-- Réglage : qui peut faire entrer quelqu'un (administrateur) -->
        <div v-if="household.can_manage" class="bg-white rounded-lg shadow-xs p-4 mb-6 flex flex-wrap items-center justify-between gap-3">
          <div>
            <div class="text-sm font-medium text-surface-800">{{ $t('Qui peut inviter dans ce cercle ?') }}</div>
            <div class="text-xs text-surface-500">{{ $t('Invitations par mail et ajout de comptes existants. Retirer un membre reste réservé au responsable du cercle.') }}</div>
          </div>
          <div class="inline-flex rounded-full border border-surface-200 p-0.5 text-sm font-semibold" role="radiogroup" :aria-label="$t('Qui peut inviter')">
            <button
              v-for="opt in [{ value: 'everyone', label: $t('Tous les membres') }, { value: 'admin', label: $t('Responsable seulement') }]"
              :key="opt.value"
              type="button"
              role="radio"
              :aria-checked="invitePolicy === opt.value"
              class="px-3.5 py-1.5 rounded-full transition-colors"
              :class="invitePolicy === opt.value ? 'bg-brand-100 text-brand-800 dark:bg-brand-500/20 dark:text-brand-300' : 'text-surface-600 hover:text-surface-900'"
              @click="setInvitePolicy(opt.value)"
            >{{ opt.label }}</button>
          </div>
        </div>

        <!-- Ajouter un membre (admin, ou tout membre si le cercle est ouvert) -->
        <div v-if="household.can_invite" class="bg-white rounded-lg shadow-xs p-4 mb-6">
          <label for="circle-invite" class="block text-sm font-medium text-surface-700 mb-2">{{ $t('Inviter un compte dans le cercle') }}</label>
          <div class="relative">
            <input
              id="circle-invite"
              v-model="search"
              type="text"
              :placeholder="$t('Rechercher par nom ou e-mail…')"
              class="block w-full px-3 py-2 border border-surface-300 rounded-md focus:ring-1 focus:ring-brand-500 focus:border-brand-500"
              @input="onSearch"
            />
            <ul
              v-if="candidates.length > 0"
              class="absolute z-10 mt-1 w-full bg-white border border-surface-200 rounded-md shadow-lg max-h-60 overflow-auto"
            >
              <li v-for="c in candidates" :key="c.id">
                <button type="button" class="w-full min-h-12 px-3 py-2 hover:bg-surface-50 flex items-center justify-between gap-3 text-left" @click="invite(c)">
                  <span class="min-w-0">
                    <span class="block font-medium text-surface-800 truncate">{{ c.name }}</span>
                    <span class="block text-sm text-surface-500 truncate">{{ c.email }}</span>
                  </span>
                  <span class="shrink-0 text-brand-700 dark:text-brand-300 text-sm font-semibold">{{ $t('Inviter') }}</span>
                </button>
              </li>
            </ul>
          </div>
        </div>

        <!-- Invités qui n'ont pas encore répondu -->
        <ul v-if="invitations.length" class="mb-6 divide-y divide-surface-100 rounded-lg bg-white shadow-xs">
          <li v-for="i in invitations" :key="i.id" class="flex items-center justify-between gap-3 px-4 py-3">
            <span>
              <span class="font-medium text-surface-800">{{ i.name }}</span>
              <span class="ml-2 text-sm text-surface-500">{{ $t('Invitation en attente') }}</span>
            </span>
            <button v-if="i.can_cancel" type="button" class="text-sm text-red-600 hover:text-red-800 dark:text-red-400 dark:hover:text-red-200" @click="cancelInvitation(i)">
              {{ $t('Annuler') }}
            </button>
          </li>
        </ul>

        <!-- Membres -->
        <span id="membres" class="block -mt-2" aria-hidden="true"></span>
        <div class="bg-white rounded-lg shadow-xs divide-y divide-surface-100">
          <div
            v-for="m in members"
            :key="m.user_id"
            class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-x-4 gap-y-2 px-4 py-3"
          >
            <div class="min-w-0">
              <span class="flex flex-wrap items-center gap-2">
                <span class="font-medium text-surface-800">{{ m.name }}</span>
                <span v-if="m.is_manager" class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-brand-100 text-brand-800">{{ $t('Responsable') }}</span>
              </span>
              <span v-if="m.email" class="block text-sm text-surface-500 truncate">{{ m.email }}</span>
            </div>
            <!-- Téléphone : sous le nom, en vrais boutons (assez hauts pour le doigt). -->
            <div v-if="household.can_manage && m.user_id !== $page.props.auth?.user?.id" class="flex items-center gap-2 shrink-0">
              <button
                type="button"
                class="h-10 px-3 rounded-lg border border-surface-200 text-sm font-medium text-surface-700 hover:bg-surface-50 hover:text-surface-900"
                :disabled="roleBusy === m.user_id"
                @click="toggleRole(m)"
              >
                {{ m.is_manager ? $t('Retirer le rôle de responsable') : $t('Nommer responsable') }}
              </button>
              <button
                type="button"
                class="h-10 px-3 rounded-lg text-sm font-medium text-red-600 dark:text-red-400 hover:bg-red-50 dark:hover:bg-red-500/10"
                :aria-label="$t('Retirer :name du cercle', { name: m.name })"
                @click="removeMember(m)"
              >
                {{ $t('Retirer') }}
              </button>
            </div>
          </div>
        </div>

        <!-- Fiches du cercle d'amis -->
        <div v-if="household.kind === 'friends'" class="mt-8">
          <h2 class="text-lg font-semibold text-surface-900 mb-1">
            {{ $t('Fiches du cercle') }}
            <span v-if="people.length" class="ml-1 text-sm font-normal text-surface-500">({{ people.length }})</span>
          </h2>
          <p class="text-sm text-surface-500 mb-4">{{ $t('Visibles des seuls membres du cercle. Une fiche créée depuis ce cercle y est rattachée automatiquement.') }}</p>

          <div v-if="household.can_manage" class="relative mb-4 max-w-md">
            <input
              v-model="personSearch"
              type="text"
              :placeholder="$t('Ajouter une fiche existante…')"
              :aria-label="$t('Ajouter une fiche existante')"
              class="form-input"
              @input="onPersonSearch"
            />
            <ul v-if="personCandidates.length" class="absolute z-10 mt-1 w-full bg-white border border-surface-200 rounded-md shadow-lg max-h-60 overflow-auto">
              <li v-for="p in personCandidates" :key="p.id">
                <button type="button" class="w-full px-3 py-2 hover:bg-surface-50 flex items-center justify-between text-left" @click="addPerson(p)">
                  <span class="font-medium text-surface-800">{{ p.name }}</span>
                  <span class="text-brand-600 text-sm font-medium">{{ $t('Ajouter') }}</span>
                </button>
              </li>
            </ul>
          </div>

          <div v-if="people.length" class="flex flex-wrap gap-2">
            <span
              v-for="p in people"
              :key="p.id"
              class="inline-flex items-center gap-2 pl-3 pr-1.5 py-1 rounded-full bg-white border border-surface-200 text-sm"
            >
              <Link :href="`/people/${p.id}`" class="font-medium text-surface-800 hover:text-brand-700">{{ p.name }}</Link>
              <button
                v-if="household.can_manage"
                type="button"
                class="w-6 h-6 rounded-full text-surface-400 hover:text-red-600 hover:bg-red-50 dark:hover:bg-red-500/10"
                :aria-label="$t('Retirer :name du cercle', { name: p.name })"
                @click="removePerson(p)"
              >×</button>
            </span>
          </div>
          <p v-else class="text-sm text-surface-500">{{ $t("Aucune fiche pour l'instant.") }}</p>
        </div>

        <!-- Galerie du cercle -->
        <div class="mt-8">
          <h2 class="text-lg font-semibold text-surface-900 mb-4">
            {{ $t('Photos du cercle') }}
            <span v-if="media.length > 0" class="ml-1 text-sm font-normal text-surface-500">({{ mediaTotal }})</span>
          </h2>

          <div v-if="media.length > 0" class="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-5 xl:grid-cols-6 gap-3">
            <MediaCard
              v-for="item in media"
              :key="item.id"
              :media="item"
              @click="handleMediaClick(item)"
            />
          </div>

          <div v-if="media.length > 0 && media.length < mediaTotal" class="mt-5 text-center">
            <button type="button" class="btn-secondary" :disabled="loadingMore" @click="showMore">
              {{ loadingMore ? $t('Chargement...') : $t('Voir plus') }}
            </button>
          </div>

          <!-- État vide -->
          <div v-if="media.length === 0" class="text-center py-12 bg-white rounded-lg shadow-xs">
            <svg class="mx-auto h-12 w-12 text-surface-300" fill="none" stroke="currentColor" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z" />
            </svg>
            <h3 class="mt-3 text-sm font-medium text-surface-900">{{ $t('Aucune photo partagée') }}</h3>
            <p class="mt-1 text-sm text-surface-500">
              <Trans text="Depuis :link, sélectionnez des médias puis « Cercle » pour les partager ici.">
                <template #link><Link href="/media" class="text-brand-600 dark:text-brand-400 font-medium hover:underline">{{ $t('Mes photos') }}</Link></template>
              </Trans>
            </p>
          </div>
        </div>
      </div>
    </div>
    <LeaveCircleModal v-if="showLeave" :household="household" @close="showLeave = false" @left="onLeft" />
    <LeaveCircleModal v-if="removing" :household="household" :member="removing" @close="removing = null" @left="onRemoved" />
  </AppLayout>
</template>

<script setup>
import { ref, onUnmounted } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import axios from 'axios';
import AppLayout from '@/Layouts/AppLayout.vue';
import CircleKindIcon from '@/Components/CircleKindIcon.vue';
import LeaveCircleModal from '@/Components/LeaveCircleModal.vue';
import { KIND_LABELS } from '@/Composables/useCircle';
import MediaCard from '@/Components/MediaCard.vue';
import { useToast } from '@/Composables/useToast';
import { useConfirm } from '@/Composables/useConfirm';
import { usePhotoSwipe } from '@/Composables/usePhotoSwipe';
import Trans from '@/Components/Trans.vue';
import ShareBranchModal from '@/Components/ShareBranchModal.vue';
import ExportMediaButton from '@/Components/ExportMediaButton.vue';
import { formatDate } from '@/utils/format';
import { t, tc } from '@/i18n';

const toast = useToast();
const { confirm } = useConfirm();

const props = defineProps({
  household: { type: Object, required: true },
  members: { type: Array, default: () => [] },
  invitations: { type: Array, default: () => [] },
  media: { type: Array, default: () => [] },
  mediaTotal: { type: Number, default: 0 },
  people: { type: Array, default: () => [] },
});

// Visionneuse partagée : photos et vidéos en lightbox (bouton « i » vers la
// fiche, accessible aux membres via la branche foyer de MediaPolicy::view) ;
// les documents ouvrent directement la fiche.
const { open: openLightbox } = usePhotoSwipe(() => props.media, {
  watchSource: () => props.media,
  detailLink: true,
});

const loadingMore = ref(false);
const showMore = () => router.reload({
  data: { photos: props.media.length + 120 },
  only: ['media', 'mediaTotal'],
  preserveUrl: true,
  onStart: () => { loadingMore.value = true; },
  onFinish: () => { loadingMore.value = false; },
});

const handleMediaClick = (item) => {
  if (!openLightbox(item)) {
    router.visit(`/media/${item.id}`);
  }
};

const search = ref('');
const candidates = ref([]);
let searchTimer = null;
onUnmounted(() => clearTimeout(searchTimer));

const onSearch = () => {
  if (searchTimer) clearTimeout(searchTimer);
  const q = search.value.trim();
  if (q.length < 2) {
    candidates.value = [];
    return;
  }
  searchTimer = setTimeout(async () => {
    try {
      const { data } = await axios.get(`/households/${props.household.id}/members/candidates`, { params: { q } });
      candidates.value = data;
    } catch {
      candidates.value = [];
    }
  }, 250);
};

const invite = async (candidate) => {
  try {
    const { data } = await axios.post(`/households/${props.household.id}/members`, { user_id: candidate.id });
    toast.success(data.message);
    search.value = '';
    candidates.value = [];
    router.reload();
  } catch (error) {
    toast.error(error.response?.data?.message || t("Erreur lors de l'invitation."));
  }
};

const cancelInvitation = async (invitation) => {
  try {
    await axios.delete(`/households/${props.household.id}/invitations/${invitation.id}`);
    router.reload({ only: ['invitations'] });
  } catch (error) {
    toast.error(error.response?.data?.message || t('Impossible d’annuler l’invitation.'));
  }
};

// Retirer un membre : mêmes choix qu'un départ (ses photos, successeur).
const removing = ref(null);
const removeMember = (member) => { removing.value = member; };

// « Pour bien démarrer » : reprendre une branche, ou entrer dans la famille.
const showShareBranch = ref(false);
function openFamily() {
  if (props.household.is_current) {
    router.visit('/family-tree');
    return;
  }
  router.post('/circles/current', { household_id: props.household.id }, { onSuccess: () => router.visit('/family-tree') });
}

// Responsables : nommer un membre, ou lui retirer le rôle (il en reste
// toujours au moins un — le serveur refuse sinon).
const roleBusy = ref(null);
async function toggleRole(member) {
  roleBusy.value = member.user_id;
  try {
    await axios.patch(`/households/${props.household.id}/members/${member.user_id}/role`, {
      role: member.is_manager ? 'member' : 'manager',
    });
    router.reload({ only: ['members'], preserveScroll: true });
  } catch (e) {
    toast.error(e.response?.data?.errors?.role?.[0] || e.response?.data?.message || t('Impossible de changer le rôle.'));
  } finally {
    roleBusy.value = null;
  }
}
const onRemoved = () => {
  toast.success(t(':name a été retiré·e du cercle.', { name: removing.value.name }));
  removing.value = null;
  router.reload();
};

// ---- Qui peut inviter (administrateur) ----
const invitePolicy = ref(props.household.invite_policy);

const setInvitePolicy = async (value) => {
  if (value === invitePolicy.value) return;
  const previous = invitePolicy.value;
  invitePolicy.value = value;
  try {
    await axios.patch(`/households/${props.household.id}`, { invite_policy: value });
  } catch (error) {
    invitePolicy.value = previous;
    toast.error(error.response?.data?.message || t('Impossible de modifier le réglage.'));
  }
};

// ---- Fiches du cercle d'amis (administrateur) ----
const personSearch = ref('');
const personCandidates = ref([]);
let personTimer = null;
onUnmounted(() => clearTimeout(personTimer));

const onPersonSearch = () => {
  clearTimeout(personTimer);
  const q = personSearch.value.trim();
  if (q.length < 2) {
    personCandidates.value = [];
    return;
  }
  personTimer = setTimeout(async () => {
    try {
      const { data } = await axios.get(`/households/${props.household.id}/people/candidates`, { params: { q } });
      personCandidates.value = data;
    } catch {
      personCandidates.value = [];
    }
  }, 250);
};

const addPerson = async (p) => {
  try {
    await axios.post(`/households/${props.household.id}/people`, { person_id: p.id });
    personSearch.value = '';
    personCandidates.value = [];
    router.reload({ only: ['people'] });
  } catch (error) {
    toast.error(error.response?.data?.message || t("Erreur lors de l'ajout."));
  }
};

const removePerson = async (p) => {
  const ok = await confirm({
    title: t('Retirer cette fiche'),
    message: t('Retirer la fiche :name du cercle ? Ses membres ne la verront plus.', { name: p.name }),
    confirmLabel: t('Retirer'),
    danger: true,
  });
  if (!ok) return;
  try {
    await axios.delete(`/households/${props.household.id}/people/${p.id}`);
    router.reload({ only: ['people'] });
  } catch (error) {
    toast.error(error.response?.data?.message || t('Erreur lors du retrait.'));
  }
};

// Quitter : fenêtre dédiée (sort de mes photos partagées, successeur…).
const showLeave = ref(false);
const leaveHousehold = () => { showLeave.value = true; };
const onLeft = () => {
  showLeave.value = false;
  toast.success(t('Vous avez quitté le cercle.'));
  router.visit('/households');
};

// Fermer une famille : 30 jours pendant lesquels un membre peut la reprendre.
async function requestClosure() {
  const ok = await confirm({
    title: t('Fermer la famille'),
    message: t('Les membres seront prévenus et auront 30 jours pour la reprendre. Ensuite, chacun garde son compte et ses photos, les fiches communes restent dans les autres familles, et les autres fiches sont gardées sans photos pour la généalogie.'),
    confirmLabel: t('Demander la fermeture'),
    danger: true,
  });
  if (!ok) return;
  try {
    await axios.post(`/households/${props.household.id}/closure`);
    router.reload({ preserveScroll: true });
  } catch (e) {
    toast.error(e.response?.data?.message || t('Impossible de demander la fermeture.'));
  }
}
async function cancelClosure() {
  await axios.delete(`/households/${props.household.id}/closure`);
  router.reload({ preserveScroll: true });
}
async function takeOver() {
  try {
    await axios.post(`/households/${props.household.id}/takeover`);
    toast.success(t('Vous êtes maintenant responsable de cette famille.'));
    router.reload({ preserveScroll: true });
  } catch (e) {
    toast.error(e.response?.data?.message || t('Impossible de reprendre la famille.'));
  }
}

const destroyHousehold = async () => {
  const ok = await confirm({
    title: t('Supprimer ce cercle'),
    message: t('Supprimer ce cercle ? Cette action est irréversible.'),
    confirmLabel: t('Supprimer'),
    danger: true,
  });
  if (!ok) return;
  try {
    await axios.delete(`/households/${props.household.id}`);
    router.visit('/households');
  } catch (error) {
    toast.error(error.response?.data?.message || t('Erreur lors de la suppression du cercle.'));
  }
};
</script>
