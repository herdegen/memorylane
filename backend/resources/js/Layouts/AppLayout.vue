<template>
  <div class="min-h-screen bg-page">
    <ImpersonationBanner />
    <!-- Fête d'anniversaire : première visite du jour d'un anniversaire -->
    <BirthdayGreeting />
    <nav class="bg-white border-b border-surface-200 sticky top-0 z-40">
      <!-- Pleine largeur : sur grand écran, le menu ne reste pas serré au
           milieu (cercle tronqué, recherche réduite à quelques lettres). -->
      <div class="px-4 sm:px-6 lg:px-8">
        <div class="flex justify-between gap-2 sm:gap-4 h-16">
          <!-- Logo + nav links -->
          <!-- Ordinateur : les liens gardent leur place, c'est la recherche qui rétrécit. -->
          <div class="flex min-w-0 xl:shrink-0">
            <div class="shrink-0 flex items-center">
              <Link href="/dashboard" class="flex items-center gap-2 group" :aria-label="$t('Accueil')">
                <!-- Logo SVG polaroid -->
                <span class="w-8 h-8 rounded-lg bg-brand-100 flex items-center justify-center group-hover:bg-brand-200 transition-colors">
                  <svg class="w-5 h-5 text-brand-600" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8">
                    <rect x="3" y="3" width="18" height="18" rx="3" ry="3"/>
                    <circle cx="12" cy="10.5" r="3.5"/>
                    <path d="M3 16l4-4 3 3 4-5 4 6"/>
                  </svg>
                </span>
                <span class="hidden lg:inline text-display text-lg text-surface-900 group-hover:text-brand-700 transition-colors">
                  MemoryLane
                </span>
              </Link>
            </div>

            <div v-if="user" class="flex items-center ml-3 sm:ml-5 min-w-0">
              <CircleSwitcher class="hidden xl:block" />
              <CircleSwitcher sheet class="xl:hidden min-w-0" @open="showAccountSheet = true" />
              <!-- Un seul cercle (téléphone, tablette) : juste son nom, pas de sélecteur -->
              <span v-if="circles.length <= 1 && current" class="xl:hidden text-sm font-semibold text-surface-700 truncate sm:max-w-32 md:max-w-44 lg:max-w-64">{{ current.name }}</span>
            </div>

            <!-- Ordinateur (≥ 1280 px) : tous les liens. En dessous ils ne
                 tiennent pas (carte, recherche et compte sortaient de l'écran). -->
            <div class="hidden ml-5 xl:flex space-x-1">
              <NavLink href="/dashboard" :active="isActive('home')">{{ $t('Accueil') }}</NavLink>
              <NavLink href="/media" :active="isActive('photos') && $page.component !== 'Media/Upload'">{{ $t('Mes photos') }}</NavLink>
              <NavLink href="/albums" :active="$page.component.startsWith('Albums/')">{{ $t('Albums') }}</NavLink>
              <NavLink v-if="!isFriends" href="/stories" :active="$page.component.startsWith('Stories/')">{{ $t('Histoires') }}</NavLink>
              <NavLink href="/people" :active="$page.component.startsWith('People/')">{{ peopleLabel }}</NavLink>
              <NavLink v-if="isFriends" href="/network" :active="$page.component.startsWith('Network/')">{{ $t('Réseau') }}</NavLink>
              <NavLink v-else href="/family-tree" :active="$page.component.startsWith('FamilyTree/') || $page.component.startsWith('Network/')">{{ $t('Arbre') }}</NavLink>
              <NavLink href="/map" :active="$page.component.startsWith('Map/')">{{ $t('Carte') }}</NavLink>
            </div>

            <!-- Tablette : les onglets du téléphone, en haut. Arbre, carte et
                 histoires sont dans les segments sous la barre. -->
            <div v-if="user" class="hidden sm:flex xl:hidden shrink-0 ml-3 md:ml-5 space-x-2 md:space-x-4">
              <NavLink href="/dashboard" :active="isActive('home')">{{ $t('Accueil') }}</NavLink>
              <NavLink href="/media" :active="isActive('photos')">{{ $t('Photos') }}</NavLink>
              <NavLink href="/albums" :active="isActive('albums')">{{ $t('Albums') }}</NavLink>
              <NavLink href="/people" :active="isActive('people')">{{ peopleLabel }}</NavLink>
            </div>
          </div>

          <!-- Right: admin + user -->
          <div class="hidden xl:flex xl:items-center gap-3 min-w-0">
            <!-- Largeur propre : la recherche ne se tasse plus à la taille de
                 son texte, et rétrécit d'abord si la place manque. -->
            <div v-if="user" class="min-w-24 w-72">
              <SearchBar />
            </div>

            <Link v-if="user" href="/media/upload" class="btn-primary shrink-0" :title="$t('Ajouter des photos')">
              <svg class="w-4 h-4 mr-1.5" fill="none" stroke="currentColor" stroke-width="2.4" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14" /></svg>
              {{ $t('Ajouter') }}
            </Link>

            <button
              @click="toggleTheme"
              class="p-2 rounded-lg text-surface-500 hover:text-surface-700 hover:bg-surface-100
                     focus:outline-hidden focus:ring-2 focus:ring-brand-500 transition-colors"
              :aria-label="isDark ? $t('Passer en mode clair') : $t('Passer en mode sombre')"
              :title="isDark ? $t('Mode clair') : $t('Mode sombre')"
            >
              <IconTheme :dark="isDark" icon-class="icon-sm" />
            </button>

            <!-- Écran moyen : icône seule (place pour la recherche) -->
            <a v-if="canOpenAdmin" href="/admin" class="btn-admin shrink-0" :title="$t('Admin')">
              <IconSettings icon-class="icon-sm min-[1600px]:mr-1.5" />
              <span class="sr-only min-[1600px]:not-sr-only">{{ $t('Admin') }}</span>
            </a>

            <template v-if="user">
              <div class="relative" ref="dropdownRef">
                <button
                  @click="showDropdown = !showDropdown"
                  :title="user.name"
                  class="flex items-center gap-2 px-3 py-2 rounded-lg text-sm font-medium text-surface-700
                         hover:bg-surface-100 hover:text-surface-900 focus:outline-hidden transition-colors"
                >
                  <span class="relative">
                    <PersonAvatar :name="user.name" :size="7" />
                    <span v-if="sharedBadge" class="absolute -top-0.5 -right-0.5 w-2.5 h-2.5 rounded-full bg-brand-600 ring-2 ring-white dark:ring-surface-50" aria-hidden="true" />
                  </span>
                  <span class="hidden min-[1600px]:inline whitespace-nowrap">{{ user.name }}</span>
                  <IconChevron class="w-4 h-4 text-surface-400 transition-transform" :class="{ 'rotate-180': showDropdown }" />
                </button>

                <div v-show="showDropdown" class="dropdown">
                  <div class="px-4 py-2.5 border-b border-surface-100">
                    <p class="text-xs font-medium text-surface-500">{{ $t('Connecté en tant que') }}</p>
                    <p class="text-sm font-semibold text-surface-900 truncate">{{ user.email }}</p>
                  </div>
                  <Link v-if="user.person_id" :href="`/people/${user.person_id}`" class="dropdown-item" @click="showDropdown = false">{{ $t('Ma fiche') }}</Link>
                  <Link href="/profile" class="dropdown-item" @click="showDropdown = false">{{ $t('Mon profil') }}</Link>
                  <Link href="/households" class="dropdown-item" @click="showDropdown = false">{{ $t('Cercles') }}</Link>
                  <Link v-if="sharedVisible" href="/shared-people" class="dropdown-item flex items-center" @click="showDropdown = false">
                    {{ $t('Fiches communes') }}
                    <span v-if="sharedBadge" class="ml-auto inline-flex items-center justify-center min-w-5 h-5 px-1.5 rounded-full bg-brand-600 text-white text-[11px] font-bold">{{ sharedBadge }}</span>
                  </Link>
                  <Link href="/recaps" class="dropdown-item" @click="showDropdown = false">{{ $t('Récaps') }}</Link>
                  <Link href="/tags" class="dropdown-item" @click="showDropdown = false">{{ $t('Tags') }}</Link>
                  <Link href="/guide" class="dropdown-item" @click="showDropdown = false">{{ $t("Guide d'utilisation") }}</Link>
                  <Link href="/tv" class="dropdown-item" @click="showDropdown = false">{{ $t('Relier une télévision') }}</Link>
                  <button type="button" class="dropdown-item w-full text-left" @click="launchTour">{{ $t('Visite guidée') }}</button>
                  <hr class="dropdown-divider" />
                  <button type="button" @click="logout" :disabled="loggingOut" class="dropdown-item w-full text-left text-red-600 dark:text-red-400 hover:bg-red-50 dark:hover:bg-red-500/10 hover:text-red-700 dark:hover:text-red-300">
                    {{ $t('Déconnexion') }}
                  </button>
                </div>
              </div>
            </template>
            <template v-else>
              <Link href="/login" class="btn-primary">{{ $t('Connexion') }}</Link>
            </template>
          </div>

          <!-- Téléphone et tablette : recherche + compte (feuille) -->
          <div class="flex items-center shrink-0 xl:hidden">
            <Link v-if="user" href="/media/upload" class="btn-primary hidden sm:inline-flex max-md:px-2.5 mr-1 md:mr-2" :aria-label="$t('Ajouter des photos')">
              <svg class="w-5 h-5 md:w-4 md:h-4 md:mr-1.5" fill="none" stroke="currentColor" stroke-width="2.4" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14" /></svg>
              <span class="hidden md:inline">{{ $t('Ajouter') }}</span>
            </Link>
            <!-- Recherche : ouvre un panneau sous la barre -->
            <button
              v-if="user"
              type="button"
              @click="toggleMobileSearch"
              class="w-11 h-11 flex items-center justify-center rounded-lg text-surface-500 hover:text-surface-700 hover:bg-surface-100 focus:outline-hidden focus:ring-2 focus:ring-brand-500 transition-colors"
              :class="{ 'bg-surface-100 text-surface-700': showMobileSearch }"
              :aria-label="showMobileSearch ? $t('Fermer la recherche') : $t('Rechercher')"
              :aria-expanded="showMobileSearch"
              aria-controls="mobile-search"
            >
              <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
              </svg>
            </button>
            <button
              v-if="user"
              type="button"
              class="w-11 h-11 flex items-center justify-center rounded-full focus:outline-hidden focus:ring-2 focus:ring-brand-500"
              :aria-label="$t('Cercles et compte')"
              data-tour="account"
              @click="showAccountSheet = true"
            >
              <span class="relative">
                <PersonAvatar :name="user.name" :size="8" />
                <span v-if="sharedBadge" class="absolute -top-0.5 -right-0.5 w-3 h-3 rounded-full bg-brand-600 ring-2 ring-white dark:ring-surface-50" aria-hidden="true" />
              </span>
            </button>
            <Link v-else href="/login" class="btn-primary">{{ $t('Connexion') }}</Link>
          </div>
        </div>
      </div>

      <!-- Recherche (téléphone, tablette) -->
      <div
        v-if="user && showMobileSearch"
        id="mobile-search"
        class="xl:hidden border-t border-surface-100 bg-white px-4 py-3"
      >
        <SearchBar full-width autofocus />
      </div>

    </nav>

    <!-- Départ de l'application programmé : rappel et annulation, partout. -->
    <!-- Sa hauteur est retranchée des pages plein écran (useTopBanner). -->
    <div v-if="user?.departure_at" ref="departureBanner" class="bg-amber-100 dark:bg-amber-500/15 text-amber-900 dark:text-amber-200 text-sm px-4 py-2 flex flex-wrap items-center justify-center gap-x-3 gap-y-1">
      <span>{{ $t('Votre départ de MemoryLane est programmé pour le :date.', { date: formatLongDate(user.departure_at) }) }}</span>
      <Link href="/account/departure" class="font-semibold underline">{{ $t('Annuler ou voir les détails') }}</Link>
    </div>

    <main class="pb-[calc(4rem+env(safe-area-inset-bottom))] sm:pb-0">
      <slot />
    </main>

    <!-- Téléphone : barre d'onglets + feuilles « Ajouter » et « Cercles & compte » -->
    <template v-if="user">
      <MobileTabBar @add="showAddSheet = true" />
      <AddSheet :open="showAddSheet" @close="showAddSheet = false" />
      <AccountSheet
        :open="showAccountSheet"
        :show-install="showInstallEntry"
        :logging-out="loggingOut"
        @close="showAccountSheet = false"
        @logout="logout"
        @tour="launchTour"
        @install="openInstall"
      />
    </template>

    <RotateNotice />
    <ToastContainer />
    <BringInDialog />
    <ConfirmDialog />
    <GuidedTour v-if="user" />
    <InstallAppTutorial v-if="showInstallTutorial" :device="installDevice" @close="showInstallTutorial = false" />
  </div>
</template>

<script setup>
import { ref, watchEffect, onMounted, onUnmounted } from 'vue';
import { formatLongDate } from '@/utils/format';
import { Link, router, usePage } from '@inertiajs/vue3';
import { useSharedPeople } from '@/Composables/useSharedPeople';
import NavLink from '@/Components/NavLink.vue';
import PersonAvatar from '@/Components/PersonAvatar.vue';
import RotateNotice from '@/Components/RotateNotice.vue';
import MobileTabBar from '@/Components/MobileTabBar.vue';
import AddSheet from '@/Components/AddSheet.vue';
import AccountSheet from '@/Components/AccountSheet.vue';
import SearchBar from '@/Components/SearchBar.vue';
import CircleSwitcher from '@/Components/CircleSwitcher.vue';
import ToastContainer from '@/Components/ToastContainer.vue';
import BringInDialog from '@/Components/BringInDialog.vue';
import ConfirmDialog from '@/Components/ConfirmDialog.vue';
import GuidedTour from '@/Components/GuidedTour.vue';
import { startTour } from '@/Composables/useTour';
import InstallAppTutorial from '@/Components/InstallAppTutorial.vue';
import { useInstallApp } from '@/Composables/useInstallApp';
import axios from 'axios';
import { IconSettings, IconChevron, IconTheme } from '@/Components/Icons';
import { useAuth } from '@/Composables/useAuth';
import { useTheme } from '@/Composables/useTheme';
import { startBackgroundFaceScan } from '@/Composables/useBackgroundFaceScan';
import ImpersonationBanner from '@/Components/ImpersonationBanner.vue';
import { useTopBanner } from '@/Composables/useTopBanner';
import BirthdayGreeting from '@/Components/BirthdayGreeting.vue';
import { usePush } from '@/Composables/usePush';
import { useCircle } from '@/Composables/useCircle';
import { useNavTab } from '@/Composables/useNavTab';

const { user, isAdmin, canOpenAdmin } = useAuth();
const { isActive } = useNavTab();
const { isDark, toggle: toggleTheme } = useTheme();
const { syncOnce: syncPushSubscription, unsubscribeThisDevice, permission: pushPermission } = usePush();
const { mode, isFriends, circles, current, peopleLabel } = useCircle();
// Bandeau « départ programmé » : sa hauteur est retirée des pages plein écran.
const departureBanner = ref(null);
useTopBanner('departure', departureBanner);

// Accent du mode (ambre famille, teal amis) : app.css recolore la palette
// `brand` sous [data-mode=friends].
watchEffect(() => {
  if (typeof document !== 'undefined') document.documentElement.dataset.mode = mode.value;
});

const showDropdown = ref(false);
const showMobileSearch = ref(false);
const showAddSheet = ref(false);
const showAccountSheet = ref(false);

const toggleMobileSearch = () => {
  showMobileSearch.value = !showMobileSearch.value;
};

// Toute navigation referme les feuilles et la recherche.
const offNavigate = router.on('navigate', () => {
  showAddSheet.value = false;
  showAccountSheet.value = false;
  showMobileSearch.value = false;
});
onUnmounted(offNavigate);

// Déconnexion : cet appareil ne doit plus recevoir les notifications du
// compte. On le désabonne AVANT (le DELETE serveur exige encore la session),
// sans jamais bloquer : un échec ou plus de 3 s d'attente → on se déconnecte
// quand même (le serveur purge de lui-même un abonnement mort).
const loggingOut = ref(false);
const PUSH_UNSUBSCRIBE_TIMEOUT_MS = 3000;
const logout = async () => {
  if (loggingOut.value) return;
  loggingOut.value = true;
  showDropdown.value = false;
  showAccountSheet.value = false;
  if (pushPermission.value === 'granted') {
    try {
      await Promise.race([
        unsubscribeThisDevice([], { background: true }),
        new Promise((resolve) => setTimeout(resolve, PUSH_UNSUBSCRIBE_TIMEOUT_MS)),
      ]);
    } catch {
      /* sans gravité : la déconnexion passe avant */
    }
  }
  router.post('/logout', {}, {
    onFinish: () => { loggingOut.value = false; },
  });
};

const page = usePage();
const { visible: sharedVisible, badge: sharedBadge } = useSharedPeople();
const launchTour = () => {
  showDropdown.value = false;
  showAccountSheet.value = false;
  startTour(page);
};

// Installation en application (PWA) : entrée du menu mobile tant que l'app
// n'est pas ouverte depuis son icône ; on retient (une fois par compte) qu'elle
// a été installée, pour le suivi dans le back-office.
const { device: installDevice, isMobile, standalone, canPromptNative, promptInstall } = useInstallApp();
const showInstallEntry = isMobile && !standalone;
const showInstallTutorial = ref(false);
const openInstall = async () => {
  showAccountSheet.value = false;
  if (canPromptNative.value && await promptInstall()) return;
  showInstallTutorial.value = true;
};
const dropdownRef = ref(null);

const handleClickOutside = (event) => {
  if (dropdownRef.value && !dropdownRef.value.contains(event.target)) {
    showDropdown.value = false;
  }
};

onMounted(() => {
  document.addEventListener('click', handleClickOutside);
  // Analyse des visages en tâche de fond pendant la navigation (silencieux,
  // singleton, sans coût s'il n'y a rien à traiter).
  if (page.props.faces_engine !== 'insightface') startBackgroundFaceScan();
  // « Se connecter en tant que » : ne pas lier ce navigateur (notifications,
  // installation) au compte du membre consulté.
  const impersonating = Boolean(page.props.impersonating);
  // Resynchronise l'abonnement push de cet appareil (rotation d'endpoint).
  if (!impersonating) syncPushSubscription();
  if (!impersonating && standalone && user.value && !user.value.onboarding?.pwa) {
    user.value.onboarding = { ...(user.value.onboarding || {}), pwa: new Date().toISOString() };
    axios.post('/onboarding/pwa').catch(() => {});
  }
});

onUnmounted(() => {
  document.removeEventListener('click', handleClickOutside);
});
</script>
