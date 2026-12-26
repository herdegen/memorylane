<template>
  <Head :title="$t('Arbre généalogique')" />
  <AppLayout :title="$t('Arbre généalogique')">
    <PeopleSegments />
    <!-- Téléphone : une personne au centre. La grande toile reste pour
         l'ordinateur, « Voir l'arbre entier » et la marche du lien de parenté. -->
    <PhoneTree v-if="phoneTree" ref="phoneTreeRef" @overview="openOverview" @loaded="resolveTreeReady" />
    <div v-else class="app-viewport flex relative">
      <!-- Backdrop (mobile, tiroir ouvert) -->
      <div
        v-if="drawerOpen"
        @click="drawerOpen = false"
        class="md:hidden fixed inset-x-0 top-16 bottom-0 z-50 bg-black/40"
        aria-hidden="true"
      ></div>

      <!-- Sidebar — colonne fixe sur desktop, tiroir escamotable sur mobile -->
      <div
        class="w-80 bg-surface-100 border-r border-surface-200 p-4 overflow-y-auto shrink-0
               max-md:fixed max-md:top-16 max-md:bottom-0 max-md:left-0 max-md:z-50
               max-md:w-[85%] max-md:max-w-xs max-md:shadow-warm-lg
               max-md:transition-transform max-md:duration-300"
        :class="drawerOpen ? 'max-md:translate-x-0' : 'max-md:-translate-x-full'"
      >
        <div class="flex items-center justify-between mb-4">
          <h2 class="text-xl font-semibold text-surface-900">{{ $t('Arbre généalogique') }}</h2>
          <div class="inline-flex rounded-full border border-surface-200 p-0.5 text-xs font-semibold max-md:hidden">
            <span class="px-3 py-1 rounded-full bg-brand-100 text-brand-800 dark:bg-brand-500/20 dark:text-brand-200">{{ $t('Arbre') }}</span>
            <Link href="/network" class="px-3 py-1 rounded-full text-surface-600 hover:text-surface-900">{{ $t('Réseau') }}</Link>
          </div>
          <button
            @click="drawerOpen = false"
            class="md:hidden -mr-1 p-1 text-surface-500 hover:text-surface-800"
            :aria-label="$t('Fermer le panneau')"
          >
            <svg class="h-6 w-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
            </svg>
          </button>
        </div>

        <!-- Person search -->
        <div class="mb-4">
          <label for="tree-search" class="block text-sm font-medium text-surface-700 mb-1">
            {{ $t('Centrer sur une personne') }}
          </label>
          <div class="relative">
            <input
              id="tree-search"
              ref="searchInput"
              v-model="searchQuery"
              type="search"
              autocomplete="off"
              :placeholder="$t('Prénom, nom…')"
              class="form-input"
            />
            <div
              v-if="searchQuery && filteredPeople.length > 0"
              class="mt-1 w-full bg-white border border-surface-200 rounded-lg shadow-warm-lg overflow-auto
                     md:absolute md:z-10 md:max-h-80 max-md:max-h-[60dvh]"
            >
              <button
                v-for="person in filteredPeople"
                :key="person.id"
                @click="centerOnPerson(person)"
                class="w-full flex items-center gap-2.5 text-left px-3 py-2 min-h-12 hover:bg-surface-50 text-sm text-surface-800"
              >
                <PersonAvatar :person="person.data" :alt="''" :size="8" class="shrink-0" fallback-class="bg-surface-200 text-surface-600 font-semibold" />
                <span class="min-w-0">
                  <span class="block font-medium truncate">{{ personLabel(person.data) }}</span>
                  <span v-if="lifespanLabel(person.data)" class="block text-xs text-surface-500">{{ lifespanLabel(person.data) }}</span>
                </span>
              </button>
            </div>
            <p v-else-if="searchQuery.trim().length > 1" class="mt-2 text-sm text-surface-500">{{ $t('Personne de ce nom dans l’arbre.') }}</p>
          </div>
        </div>

        <!-- Selected person detail (desktop — sur mobile c'est l'encart bas qui joue ce rôle) -->
        <div v-if="selectedPerson" class="mt-4 bg-surface-50 rounded-xl border border-surface-100 overflow-hidden max-md:hidden">
          <!-- Entête : avatar + identité + bascule édition -->
          <div class="flex items-start gap-3 p-4 pb-3">
            <PersonAvatar
              :person="selectedPerson.data"
              :alt="personLabel(selectedPerson.data)"
              shape="rounded"
              eager
              class="w-16 h-16"
              photo-class="border border-surface-200"
              fallback-class="bg-brand-100 text-brand-700 text-xl font-semibold"
            />
            <div class="min-w-0 flex-1">
              <h3 class="font-semibold text-surface-900 leading-tight">{{ personLabel(selectedPerson.data) }}</h3>
              <p class="text-xs text-surface-500 mt-0.5">
                {{ [genderLabel(selectedPerson.data.gender), lifespanLabel(selectedPerson.data)].filter(Boolean).join(' · ') || '—' }}
              </p>
            </div>
            <button
              v-if="selectedPerson.can_edit"
              @click="editing ? (editing = false) : startEdit()"
              class="p-1.5 rounded-lg shrink-0 transition-colors"
              :class="editing ? 'bg-brand-100 text-brand-700 dark:bg-brand-500/15 dark:text-brand-300' : 'text-surface-400 hover:text-surface-600 hover:bg-surface-100'"
              :title="editing ? $t(`Fermer l'édition`) : $t('Modifier les informations')"
              :aria-pressed="editing"
            >
              <svg class="w-4.5 h-4.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z" />
              </svg>
            </button>
          </div>

          <!-- Mode lecture : état civil + famille (inspiration Geneanet) -->
          <div v-if="!editing" class="px-4 pb-4">
            <dl class="space-y-2 text-sm">
              <div v-if="selectedPerson.data.birth_date || selectedPerson.data.birth_place">
                <dt class="text-[11px] font-semibold uppercase tracking-wider text-surface-400">{{ $t('Naissance') }}</dt>
                <dd class="text-surface-700">
                  {{ selectedPerson.data.birth_date ? formatLongDate(selectedPerson.data.birth_date) : $t('Date inconnue') }}
                  <span v-if="selectedPerson.data.birth_place" class="text-surface-500"> — {{ selectedPerson.data.birth_place }}</span>
                </dd>
              </div>
              <div v-if="selectedPerson.data.death_date || selectedPerson.data.death_place">
                <dt class="text-[11px] font-semibold uppercase tracking-wider text-surface-400">{{ $t('Décès') }}</dt>
                <dd class="text-surface-700">
                  {{ selectedPerson.data.death_date ? formatLongDate(selectedPerson.data.death_date) : $t('Date inconnue') }}
                  <span v-if="selectedPerson.data.death_place" class="text-surface-500"> — {{ selectedPerson.data.death_place }}</span>
                  <span v-if="ageLabel(selectedPerson.data)" class="text-surface-500"> ({{ ageLabel(selectedPerson.data) }})</span>
                </dd>
              </div>
              <div v-if="selectedPerson.data.maiden_name">
                <dt class="text-[11px] font-semibold uppercase tracking-wider text-surface-400">{{ $t('Nom de naissance') }}</dt>
                <dd class="text-surface-700">{{ selectedPerson.data.maiden_name }}</dd>
              </div>
            </dl>

            <!-- Nudge de complétion : infos d'état civil manquantes -->
            <button
              v-if="selectedPerson.can_edit && missingInfoLabel"
              @click="startEdit"
              class="mt-3 w-full text-left text-xs text-brand-700 dark:text-brand-400 border border-dashed border-brand-300 dark:border-brand-500/40 rounded-lg px-3 py-2 hover:bg-brand-50 dark:hover:bg-brand-500/10 transition-colors"
            >
              {{ $t('+ Compléter : :fields', { fields: missingInfoLabel }) }}
            </button>

            <!-- Famille proche, cliquable pour naviguer dans l'arbre -->
            <div v-for="group in familyGroups" :key="group.label" class="mt-3">
              <p class="text-[11px] font-semibold uppercase tracking-wider text-surface-400 mb-1">{{ group.label }}</p>
              <button
                v-for="member in group.people"
                :key="member.id"
                @click="centerOnPerson(member)"
                class="w-full flex items-center gap-2 px-2 py-1.5 -mx-2 rounded-lg text-left hover:bg-surface-100 transition-colors"
              >
                <PersonAvatar
                  :person="member.data"
                  :alt="personLabel(member.data)"
                  :size="7"
                  photo-class="border border-surface-200"
                  fallback-class="bg-surface-200 text-surface-500 font-semibold"
                />
                <span class="text-sm text-surface-700 truncate">{{ personLabel(member.data) }}</span>
                <span v-if="member.data.birth_date" class="ml-auto text-xs text-surface-400 shrink-0">
                  {{ member.data.birth_date.substring(0, 4) }}
                </span>
              </button>
            </div>

            <Link
              :href="`/people/${selectedPerson.id}`"
              class="mt-4 inline-flex items-center text-sm font-medium text-brand-600 hover:text-brand-800"
            >
              {{ $t('Voir la fiche complète') }} &rarr;
            </Link>
          </div>

          <!-- Mode édition rapide : état civil complet -->
          <form v-else @submit.prevent="saveEdit" class="px-4 pb-4 space-y-3">
            <div class="grid grid-cols-2 gap-2">
              <div>
                <label for="tree-edit-first_name" class="block text-xs font-medium text-surface-500 mb-1">{{ $t('Prénom(s)') }}</label>
                <input id="tree-edit-first_name" v-model="editForm.first_name" type="text" required class="form-input !py-1.5 text-sm" />
              </div>
              <div>
                <label for="tree-edit-last_name" class="block text-xs font-medium text-surface-500 mb-1">{{ $t('Nom') }}</label>
                <input id="tree-edit-last_name" v-model="editForm.last_name" type="text" class="form-input !py-1.5 text-sm" />
              </div>
            </div>
            <div>
              <label for="tree-edit-maiden_name" class="block text-xs font-medium text-surface-500 mb-1">{{ $t('Nom de naissance') }}</label>
              <input id="tree-edit-maiden_name" v-model="editForm.maiden_name" type="text" :placeholder="$t('Si différent')" class="form-input !py-1.5 text-sm" />
            </div>
            <div>
              <label for="tree-edit-gender" class="block text-xs font-medium text-surface-500 mb-1">{{ $t('Genre') }}</label>
              <select id="tree-edit-gender" v-model="editForm.gender" class="form-input !py-1.5 text-sm">
                <option value="U">{{ $t('Non spécifié') }}</option>
                <option value="M">{{ $t('Masculin') }}</option>
                <option value="F">{{ $t('Féminin') }}</option>
              </select>
            </div>
            <div class="grid grid-cols-2 gap-2">
              <div>
                <label for="tree-edit-birth_date" class="block text-xs font-medium text-surface-500 mb-1">{{ $t('Naissance') }}</label>
                <input id="tree-edit-birth_date" v-model="editForm.birth_date" type="date" class="form-input !py-1.5 text-sm" />
              </div>
              <div>
                <label for="tree-edit-birth_place" class="block text-xs font-medium text-surface-500 mb-1">{{ $t('Lieu de naissance') }}</label>
                <input id="tree-edit-birth_place" v-model="editForm.birth_place" type="text" :placeholder="$t('Ville, pays')" class="form-input !py-1.5 text-sm" />
              </div>
            </div>
            <div class="grid grid-cols-2 gap-2">
              <div>
                <label for="tree-edit-death_date" class="block text-xs font-medium text-surface-500 mb-1">{{ $t('Décès') }}</label>
                <input id="tree-edit-death_date" v-model="editForm.death_date" type="date" class="form-input !py-1.5 text-sm" />
              </div>
              <div>
                <label for="tree-edit-death_place" class="block text-xs font-medium text-surface-500 mb-1">{{ $t('Lieu de décès') }}</label>
                <input id="tree-edit-death_place" v-model="editForm.death_place" type="text" :placeholder="$t('Ville, pays')" class="form-input !py-1.5 text-sm" />
              </div>
            </div>
            <p v-for="(msgs, field) in editErrors" :key="field" class="text-xs text-red-600 dark:text-red-400">
              {{ Array.isArray(msgs) ? msgs[0] : msgs }}
            </p>
            <div class="flex items-center justify-end gap-2 pt-1">
              <button type="button" @click="editing = false" class="px-3 py-1.5 text-sm text-surface-600 hover:text-surface-800">
                {{ $t('Annuler') }}
              </button>
              <button
                type="submit"
                :disabled="saving"
                class="px-3.5 py-1.5 text-sm font-medium text-white bg-brand-600 rounded-lg hover:bg-brand-700 disabled:opacity-50"
              >
                {{ saving ? $t('Enregistrement…') : $t('Enregistrer') }}
              </button>
            </div>
          </form>
        </div>

        <!-- Stats (le tuto de l'arbre y accroche sa bulle « Et voici votre famille ») -->
        <div class="mt-4 p-3 bg-brand-50 rounded-lg dark:bg-brand-500/10" data-tour="tree-count">
          <div class="text-sm text-surface-600">
            {{ $tc(":count personne dans l'arbre|:count personnes dans l'arbre", treeNodes.length) }}
          </div>
        </div>

        <p class="mt-4 text-xs text-surface-400 leading-relaxed">
          <span class="max-md:hidden">{{ $t('Molette pour zoomer, glisser pour déplacer. Cliquez sur une carte pour afficher les détails de la personne ici.') }}</span>
          <span class="md:hidden">{{ $t('Pincez pour zoomer, glissez à un doigt pour déplacer. Touchez une personne pour ouvrir sa fiche.') }}</span>
        </p>
      </div>

      <!-- Tree container -->
      <div class="flex-1 relative bg-surface-50 overflow-hidden">
        <!-- Bouton d'ouverture du panneau (mobile) -->
        <button
          @click="openSearch"
          class="md:hidden absolute top-3 left-3 z-10 inline-flex items-center gap-1.5
                 rounded-full bg-white/90 backdrop-blur px-3.5 h-11 text-sm font-medium
                 text-surface-700 shadow-warm border border-surface-200
                 dark:bg-surface-100/90"
          >
          <svg class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
            <circle cx="11" cy="11" r="6" /><path stroke-linecap="round" d="M20 20l-4.5-4.5" />
          </svg>
          {{ $t('Rechercher') }}
        </button>

        <button
          type="button"
          class="md:hidden absolute bottom-6 left-3 z-10 h-11 px-4 rounded-full bg-white border border-surface-300 text-sm font-semibold text-surface-900 shadow-warm"
          @click="closeOverview"
        >← {{ $t('Vue simple') }}</button>

        <!-- Bascule Arbre | Réseau (mobile) : la bascule du panneau est masquée
             sous md et le menu mobile n'affiche « Réseau » qu'en mode amis. -->
        <div
          class="md:hidden absolute top-3 right-3 z-10 inline-flex rounded-full border border-surface-200
                 bg-white/90 backdrop-blur p-0.5 text-xs font-semibold shadow-warm-sm dark:bg-surface-100/90"
        >
          <span class="px-4 py-2 rounded-full bg-brand-100 text-brand-800 dark:bg-brand-500/20 dark:text-brand-200">{{ $t('Arbre') }}</span>
          <Link href="/network" class="px-4 py-2 rounded-full text-surface-600 hover:text-surface-900">{{ $t('Réseau') }}</Link>
        </div>

        <!-- Contrôles de vue : tout voir / recentrer -->
        <div
          v-show="!loading && treeNodes.length > 0"
          class="absolute bottom-4 right-4 z-10 flex flex-col gap-2 transition-all"
          :class="{ 'max-md:bottom-28': mobileCardVisible }"
        >
          <button
            @click="fitAll"
            class="inline-flex items-center gap-1.5 rounded-full bg-white/90 backdrop-blur
                   px-3 min-h-11 min-w-11 justify-center text-sm font-medium text-surface-700 shadow-warm
                   border border-surface-200 hover:bg-white dark:bg-surface-100/90"
            :aria-label="$t(`Voir tout l'arbre`)"
          >
            <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 8V6a2 2 0 012-2h2M4 16v2a2 2 0 002 2h2m8-16h2a2 2 0 012 2v2m-4 12h2a2 2 0 002-2v-2" />
            </svg>
            <span class="max-md:hidden">{{ $t('Tout voir') }}</span>
          </button>
          <button
            @click="recenter"
            class="inline-flex items-center gap-1.5 rounded-full bg-white/90 backdrop-blur
                   px-3 min-h-11 min-w-11 justify-center text-sm font-medium text-surface-700 shadow-warm
                   border border-surface-200 hover:bg-white dark:bg-surface-100/90"
            :aria-label="$t('Recentrer sur la personne sélectionnée')"
          >
            <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 3v3m0 12v3m9-9h-3M6 12H3m15 0a6 6 0 11-12 0 6 6 0 0112 0zm-5 0a1 1 0 11-2 0 1 1 0 012 0z" />
            </svg>
            <span class="max-md:hidden">{{ $t('Recentrer') }}</span>
          </button>
        </div>

        <!-- Empty state -->
        <div v-if="!loading && treeNodes.length === 0" class="absolute inset-0 flex items-center justify-center">
          <div class="text-center">
            <svg class="mx-auto h-16 w-16 text-surface-300 mb-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0z" />
            </svg>
            <p class="text-surface-500 mb-4">{{ $t('Aucune personne avec des liens familiaux.') }}</p>
            <Link href="/people" class="btn-primary">{{ $t('Gérer les personnes') }}</Link>
          </div>
        </div>

        <!-- family-chart mount point -->
        <div
          v-show="!loading && treeNodes.length > 0"
          id="ml-family-chart"
          data-tour="tree"
          ref="chartRef"
          class="f3 ml-tree w-full h-full"
        ></div>

        <!-- Encart bas (mobile) : aperçu de la personne touchée + accès à sa fiche -->
        <Transition
          enter-active-class="transition duration-200 ease-out"
          enter-from-class="translate-y-full opacity-0"
          enter-to-class="translate-y-0 opacity-100"
          leave-active-class="transition duration-150 ease-in"
          leave-from-class="translate-y-0 opacity-100"
          leave-to-class="translate-y-full opacity-0"
        >
          <div
            v-if="mobileCardVisible"
            class="md:hidden absolute inset-x-3 bottom-8 z-20 bg-white/95 dark:bg-surface-100/95 backdrop-blur border border-surface-200 rounded-2xl shadow-warm-lg p-3"
          >
            <div class="flex items-center gap-3">
              <PersonAvatar
                :person="selectedPerson.data"
                :alt="personLabel(selectedPerson.data)"
                shape="rounded"
                eager
                class="w-14 h-14"
                photo-class="border border-surface-200"
                fallback-class="bg-brand-100 text-brand-700 text-lg font-semibold"
              />
              <div class="min-w-0 flex-1">
                <p class="font-semibold text-surface-900 leading-tight truncate">{{ personLabel(selectedPerson.data) }}</p>
                <p class="text-xs text-surface-500 mt-0.5 truncate">
                  {{ [lifespanLabel(selectedPerson.data), selectedPerson.data.birth_place].filter(Boolean).join(' · ') || $t('Aucune information') }}
                </p>
              </div>
              <Link
                :href="`/people/${selectedPerson.id}`"
                class="shrink-0 inline-flex items-center rounded-full bg-brand-600 text-white text-sm font-medium px-3.5 py-2 hover:bg-brand-700"
              >
                {{ $t('Voir la fiche') }}
              </Link>
              <button
                @click="mobileCard = false"
                class="shrink-0 p-1 text-surface-400 hover:text-surface-600"
                :aria-label="$t('Fermer')"
              >
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                  <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                </svg>
              </button>
            </div>
          </div>
        </Transition>

        <!-- Marche du lien de parenté (arrivée via « Lien de parenté » d'une fiche) -->
        <div
          v-if="kinship"
          class="absolute bottom-6 left-1/2 -translate-x-1/2 z-30 w-[min(92%,560px)] bg-white/95 backdrop-blur border border-surface-200 rounded-2xl shadow-warm-lg px-5 py-4"
        >
          <div class="flex items-start justify-between gap-3">
            <div class="min-w-0">
              <p class="text-xs font-semibold uppercase tracking-widest text-brand-700">{{ $t('Lien de parenté') }}</p>
              <p class="text-sm font-semibold text-surface-900 mt-0.5">
                <template v-if="kinship.found">
                  {{ kinship.relation_label
                    ? $t(':name est :relation', { name: kinship.path[kinship.path.length - 1].name, relation: kinship.relation_label })
                    : $tc(':name est relié·e à vous en :count lien|:name est relié·e à vous en :count liens', kinship.steps, { name: kinship.path[kinship.path.length - 1].name }) }}
                </template>
                <template v-else>{{ $t("Aucun lien de parenté trouvé dans l'arbre.") }}</template>
              </p>
            </div>
            <button @click="stopKinship" class="text-surface-400 hover:text-surface-600 shrink-0" :aria-label="$t('Fermer')">
              <svg class="w-4.5 h-4.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" /></svg>
            </button>
          </div>

          <template v-if="kinship.found">
            <!-- Fil du chemin : la personne courante est mise en avant -->
            <div class="mt-3 flex items-center gap-1 flex-wrap text-xs">
              <template v-for="(p, i) in kinship.path" :key="p.id">
                <span
                  class="inline-flex items-center gap-1.5 px-2 py-1 rounded-full transition-all"
                  :class="i === kinshipStep
                    ? 'bg-brand-600 text-white font-semibold'
                    : i < kinshipStep ? 'bg-brand-100 dark:bg-brand-500/15 text-brand-800 dark:text-brand-300' : 'bg-surface-100 text-surface-500'"
                >
                  <img v-if="p.avatar_url" :src="p.avatar_url" class="w-4.5 h-4.5 rounded-full object-cover" />
                  {{ i === 0 ? $t('Vous') : p.name.split(' ')[0] }}
                </span>
                <svg v-if="i < kinship.path.length - 1" class="w-3 h-3 text-surface-300 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M9 5l7 7-7 7" /></svg>
              </template>
            </div>
            <div class="mt-2 flex items-center justify-between gap-3">
              <p class="text-xs text-surface-500 min-h-4">
                <template v-if="kinshipApexView">
                  {{ $t('Vue depuis :name, votre ancêtre commun — les deux branches sont en surbrillance.', { name: kinship.path[kinship.apex_index].name.split(' ')[0] }) }}
                </template>
                <template v-else-if="kinshipStep > 0">… {{ kinship.edge_labels[kinshipStep - 1] }}</template>
                <template v-else>{{ $t('Départ : votre fiche') }}</template>
              </p>
              <div class="flex gap-2 shrink-0">
                <button
                  v-if="kinshipStep < kinship.path.length - 1"
                  @click="finishKinshipWalk"
                  class="text-xs font-medium text-surface-500 hover:text-surface-700"
                >{{ $t('Passer') }}</button>
                <button
                  v-else
                  @click="startKinshipWalk"
                  class="text-xs font-medium text-brand-700 dark:text-brand-400 hover:underline"
                >{{ $t('Rejouer') }}</button>
              </div>
            </div>
          </template>
        </div>

        <!-- Loading -->
        <div v-if="loading" class="absolute inset-0 flex items-center justify-center bg-white/75 dark:bg-surface-50/75">
          <svg class="animate-spin h-8 w-8 text-brand-600" fill="none" viewBox="0 0 24 24">
            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" />
            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z" />
          </svg>
        </div>
      </div>
    </div>
  </AppLayout>
</template>

<script setup>
import { nextTick, ref, reactive, computed, watch, onMounted, onBeforeUnmount } from 'vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import PeopleSegments from '@/Components/PeopleSegments.vue';
import PhoneTree from '@/Components/Tree/PhoneTree.vue';
import PersonAvatar from '@/Components/PersonAvatar.vue';
import axios from 'axios';
import * as f3 from 'family-chart';
import 'family-chart/styles/family-chart.css';
import { personLabel } from '@/utils/personName';
import { searchPeople } from '@/utils/personSearch';
import { formatLongDate } from '@/utils/format';
import { useToast } from '@/Composables/useToast';
import { escapeHtml } from '@/utils/html';
import { apiError } from '@/utils/apiError';
import { t, tc } from '@/i18n';
import { provideTourActions } from '@/Composables/useTour';

const toast = useToast();

const chartRef = ref(null);
const treeNodes = ref([]);      // données brutes (format backend) pour la sidebar
const loading = ref(true);
const searchQuery = ref('');
const selectedPerson = ref(null);
const drawerOpen = ref(false);   // tiroir sidebar (mobile)
const searchInput = ref(null);
// Téléphone : « Rechercher » ouvre le tiroir, clavier prêt.
const openSearch = () => {
  drawerOpen.value = true;
  nextTick(() => searchInput.value?.focus({ preventScroll: true }));
};
const mobileCard = ref(false);   // encart bas (mobile) sur la personne touchée

let chart = null;
let rawById = {};

// Sous ce breakpoint (= md de Tailwind), on démarre l'arbre zoomé sur la
// personne principale plutôt que cadré en entier (sinon cartes illisibles).
const isMobile = () => window.matchMedia('(max-width: 767px)').matches;
const MOBILE_TREE_SCALE = 1;     // niveau de zoom initial mobile (cartes + photos lisibles)
const DESKTOP_TREE_SCALE = 0.9;  // idem desktop : on démarre sur « moi », pas sur l'arbre entier

// Cartes mobiles : photo nettement plus grande, moins de texte à l'écran mais
// lisible sans zoomer. Desktop : format d'origine.
const MOBILE_CARD = { dim: { w: 240, h: 112, img_w: 96, img_h: 96, img_x: 0, img_y: 0 }, x: 270, y: 210 };
const DESKTOP_CARD = { dim: { w: 280, h: 96, img_w: 80, img_h: 80, img_x: 0, img_y: 0 }, x: 300, y: 190 };

// L'animation d'ouverture (déploiement des cartes) ne joue qu'une fois par
// jour et par navigateur : ensuite l'arbre apparaît directement en place.
const TREE_INTRO_KEY = 'tree_intro_date';
const introPlayedToday = () => localStorage.getItem(TREE_INTRO_KEY) === new Date().toDateString();

const filteredPeople = computed(() => {
  if (!searchQuery.value) return [];
  // Recherche insensible aux accents + tolérante aux fautes (helper partagé).
  return searchPeople(searchQuery.value, treeNodes.value, n => n.data.name, n => n.data).slice(0, 10);
});

// L'encart mobile ne s'affiche pas pendant la marche du lien de parenté
// (elle sélectionne les personnes en boucle et a sa propre bannière basse).
const mobileCardVisible = computed(() => mobileCard.value && !!selectedPerson.value && !kinship.value);

// ---- Panneau détail : état civil & famille -------------------------------

function genderLabel(g) {
  return { M: t('Homme'), F: t('Femme') }[g] || null;
}

// Âge révolu entre deux dates (naissance → décès ou aujourd'hui).
function ageBetween(birth, end) {
  const b = new Date(birth);
  const e = end ? new Date(end) : new Date();
  let age = e.getFullYear() - b.getFullYear();
  const m = e.getMonth() - b.getMonth();
  if (m < 0 || (m === 0 && e.getDate() < b.getDate())) age--;
  return age >= 0 ? age : null;
}

// « à 74 ans » (au décès) — null si la naissance manque.
function ageLabel(d) {
  if (!d.birth_date || !d.death_date) return null;
  const age = ageBetween(d.birth_date, d.death_date);
  return age === null ? null : tc('à :count an|à :count ans', age);
}

// Sous le nom : « 1950 – 2020 » ou « 74 ans » pour les vivants.
function lifespanLabel(d) {
  if (d.death_date) return yearSpan(d.birth_date, d.death_date);
  if (d.birth_date) {
    const age = ageBetween(d.birth_date, null);
    // Décès non renseigné : au-delà de 105 ans, on ne dit pas « 242 ans ».
    return age === null || age > 105 ? d.birth_date.substring(0, 4) : tc(':count an|:count ans', age);
  }
  return null;
}

// Ce qui manque à l'état civil, pour le nudge « + Compléter » des éditeurs.
const missingInfoLabel = computed(() => {
  const d = selectedPerson.value?.data;
  if (!d) return null;
  const missing = [];
  if (!d.birth_date) missing.push(t('date de naissance'));
  if (!d.birth_place) missing.push(t('lieu de naissance'));
  if (!d.gender || d.gender === 'U') missing.push(t('genre'));
  return missing.length ? missing.join(', ') : null;
});

// Famille proche de la personne sélectionnée (parents / conjoints / enfants /
// fratrie), résolue depuis les données déjà chargées de l'arbre.
const familyGroups = computed(() => {
  const p = selectedPerson.value;
  if (!p) return [];
  const get = (id) => (id && rawById[id]) || null;
  const parents = [get(p.rels.father), get(p.rels.mother)].filter(Boolean);
  const spouses = (p.rels.spouses || []).map(get).filter(Boolean);
  const children = (p.rels.children || []).map(get).filter(Boolean);
  const siblings = treeNodes.value.filter(n =>
    n.id !== p.id && (
      (p.rels.father && n.rels.father === p.rels.father) ||
      (p.rels.mother && n.rels.mother === p.rels.mother)
    ));
  return [
    { label: t('Parents'), people: parents },
    { label: spouses.length > 1 ? t('Conjoints') : t('Conjoint·e'), people: spouses },
    { label: t('Enfants'), people: children },
    { label: t('Frères et sœurs'), people: siblings },
  ].filter(g => g.people.length);
});

// ---- Édition rapide (panneau desktop) ------------------------------------

const editing = ref(false);
const saving = ref(false);
const editErrors = ref({});

const editForm = reactive({
  first_name: '', last_name: '', maiden_name: '', gender: 'U',
  birth_date: '', birth_place: '', death_date: '', death_place: '',
});

// Changer de personne referme le formulaire (il pré-remplit l'ancienne fiche).
watch(selectedPerson, () => { editing.value = false; editErrors.value = {}; });

function startEdit() {
  const d = selectedPerson.value.data;
  // Fallback si prénom/nom séparés absents : même découpe que le backend
  // (dernier mot = nom de famille).
  const parts = (d.name || '').trim().split(/\s+/).filter(Boolean);
  editForm.first_name = d.first_name || (parts.length > 1 ? parts.slice(0, -1).join(' ') : parts[0] || '');
  editForm.last_name = d.last_name || (parts.length > 1 ? parts[parts.length - 1] : '');
  editForm.maiden_name = d.maiden_name || '';
  editForm.gender = d.gender || 'U';
  editForm.birth_date = d.birth_date || '';
  editForm.birth_place = d.birth_place || '';
  editForm.death_date = d.death_date || '';
  editForm.death_place = d.death_place || '';
  editErrors.value = {};
  editing.value = true;
}

async function saveEdit() {
  const person = selectedPerson.value;
  saving.value = true;
  editErrors.value = {};
  try {
    const { data } = await axios.put(`/people/${person.id}`, { ...editForm });
    // Mise à jour locale du nœud avec ce que le serveur a enregistré (une
    // fiche commune peut garder une correction en proposition), dates
    // ramenées au format Y-m-d (le serveur les renvoie en ISO complet).
    const day = (value) => (value ? String(value).slice(0, 10) : null);
    Object.assign(person.data, {
      name: data.person.name,
      first_name: data.person.first_name,
      last_name: data.person.last_name,
      maiden_name: data.person.maiden_name,
      gender: data.person.gender,
      birth_date: day(data.person.birth_date),
      birth_place: data.person.birth_place || null,
      death_date: day(data.person.death_date),
      death_place: data.person.death_place || null,
    });
    if (data.proposed) toast.success(data.proposed.message);
    // Répercute nom + années sur les cartes de l'arbre.
    if (chart) {
      chart.updateData(toChartData(treeNodes.value));
      chart.updateTree({});
    }
    editing.value = false;
    toast.success(t('Informations mises à jour'));
  } catch (e) {
    if (e.response?.status === 422) {
      editErrors.value = e.response.data.errors || {};
    } else {
      toast.error(apiError(e, t("Impossible d'enregistrer.")));
    }
  } finally {
    saving.value = false;
  }
}

// Année de naissance – décès, pour la 2e ligne de carte
function yearSpan(birth, death) {
  const b = birth ? birth.substring(0, 4) : '';
  const d = death ? death.substring(0, 4) : '';
  if (b && d) return `${b} – ${d}`;
  if (b) return b;
  if (d) return `† ${d}`;
  return '';
}

// Transforme le format backend (rels.father/mother) → format family-chart (rels.parents[])
// en filtrant toute référence vers une personne absente du jeu de données.
// ⚠️ family-chart construit ses cartes en innerHTML (texte ET <img src>) : les
// champs affichés sont donc échappés ici. Ces données ne servent qu'au rendu
// des cartes — le panneau et la recherche lisent les données brutes (rawById).
function toChartData(raw) {
  const known = new Set(raw.map(n => n.id));
  return raw.map(n => ({
    id: n.id,
    data: {
      // Nom composé (Prénom Nom (nom de naissance)) pour des cartes lisibles.
      name: escapeHtml(personLabel(n.data)),
      gender: n.data.gender,
      birth_date: n.data.birth_date,
      years: escapeHtml(yearSpan(n.data.birth_date, n.data.death_date)),
      // Bug corrigé : l'avatar n'était pas transmis -> les photos ne
      // s'affichaient jamais sur les cartes.
      avatar_url: n.data.avatar_url ? escapeHtml(n.data.avatar_url) : null,
      // object-position centré sur le visage (issue #51), appliqué au DOM
      // par l'observer applyFacePositions (family-chart ne le gère pas).
      avatar_position: n.data.avatar_position || null,
    },
    rels: {
      parents: [n.rels.father, n.rels.mother].filter(id => id && known.has(id)),
      spouses: (n.rels.spouses || []).filter(id => id && known.has(id)),
      children: (n.rels.children || []).filter(id => id && known.has(id)),
    },
  }));
}

// Choisit une personne « centrale » par défaut (max de liens directs).
function pickMainId(raw) {
  let best = raw[0];
  let bestScore = -1;
  for (const n of raw) {
    const score =
      (n.rels.father ? 1 : 0) +
      (n.rels.mother ? 1 : 0) +
      (n.rels.spouses?.length || 0) +
      (n.rels.children?.length || 0);
    if (score > bestScore) { bestScore = score; best = n; }
  }
  return best?.id;
}

// Point de départ de l'arbre : la fiche de l'utilisateur connecté si elle est
// présente dans l'arbre, sinon la personne la plus centrale.
function initialMainId(raw) {
  // Arrivée depuis une fiche (« Voir dans l'arbre »).
  const asked = new URLSearchParams(window.location.search).get('personne');
  if (asked && rawById[asked]) return asked;
  const pid = usePage().props?.auth?.user?.person_id;
  if (pid && rawById[pid]) return pid;
  return pickMainId(raw);
}

function renderChart() {
  const raw = treeNodes.value;
  if (!raw.length || !chartRef.value) return;

  const data = toChartData(raw);
  const mainId = initialMainId(raw);
  if (rawById[mainId]) selectedPerson.value = rawById[mainId];

  const skipIntro = introPlayedToday();
  const card = isMobile() ? MOBILE_CARD : DESKTOP_CARD;

  chart = f3.createChart('#ml-family-chart', data)
    .setTransitionTime(skipIntro ? 0 : 700)
    .setCardXSpacing(card.x)
    .setCardYSpacing(card.y)
    .setOrientationVertical()
    .updateMainId(mainId);

  chart.setCardHtml()
    .setCardDisplay([['name'], ['years']])
    .setCardImageField('avatar_url')
    // imageRect : carte rectangulaire avec photo À GAUCHE et texte à droite
    // (nom + années), pour TOUS — silhouette si pas de photo. Cartes agrandies.
    .setStyle('imageRect')
    .setCardDim(card.dim)
    .setOnCardClick((e, d) => {
      const id = d?.data?.id || d?.id;
      if (id && rawById[id]) selectedPerson.value = rawById[id];
      if (id) {
        chart.updateMainId(id);
        chart.updateTree({ tree_position: 'main_to_middle' });
      }
      // Sur mobile, le panneau latéral est fermé : l'encart bas donne accès à la fiche.
      if (id && isMobile()) mobileCard.value = true;
    });

  // Démarrage zoomé sur la personne principale (la fiche de l'utilisateur
  // connecté) plutôt que sur l'arbre entier — « Vue d'ensemble » reste à un clic.
  chart.updateTree({
    initial: false,
    tree_position: 'main_to_middle',
    scale: isMobile() ? MOBILE_TREE_SCALE : DESKTOP_TREE_SCALE,
  });

  if (skipIntro) {
    // Rendu instantané aujourd'hui : on réarme les transitions juste après,
    // pour que les interactions (recentrage, marche du lien de parenté…)
    // restent animées.
    setTimeout(() => { if (chart) chart.setTransitionTime(700); }, 100);
  } else {
    localStorage.setItem(TREE_INTRO_KEY, new Date().toDateString());
  }
}

function centerOnPerson(person) {
  selectedPerson.value = rawById[person.id] || person;
  searchQuery.value = '';
  drawerOpen.value = false;   // referme le tiroir sur mobile après un choix
  if (isMobile()) mobileCard.value = true;
  if (chart) {
    chart.updateMainId(person.id);
    chart.updateTree({ tree_position: 'main_to_middle' });
  }
}

// Dézoome pour cadrer l'arbre entier (vue d'ensemble).
function fitAll() {
  if (chart) chart.updateTree({ tree_position: 'fit' });
}

// Recentre sur la personne sélectionnée (ou cadre tout si aucune).
function recenter() {
  if (!chart) return;
  if (selectedPerson.value) {
    chart.updateMainId(selectedPerson.value.id);
    chart.updateTree({ tree_position: 'main_to_middle', scale: isMobile() ? MOBILE_TREE_SCALE : undefined });
  } else {
    chart.updateTree({ tree_position: 'fit' });
  }
}

// ---- Cadrage intelligent des photos de cartes (issue #51) ------------------
// family-chart recrée les cartes à chaque updateTree : un MutationObserver
// réapplique l'object-position (centre du visage, calculé côté serveur pour
// les avatars « photo entière ») sur l'<img> de chaque carte recréée.
let faceObserver = null;

function applyFacePositions() {
  if (!chartRef.value) return;
  chartRef.value.querySelectorAll('.card[data-id]').forEach((el) => {
    const data = rawById[el.getAttribute('data-id')]?.data;
    const position = data?.avatar_position;
    const img = el.querySelector('img');
    if (img && position) img.style.objectPosition = position;
    // Personne d'une histoire de famille : petit livre en coin de carte.
    const inner = el.querySelector('.card-inner');
    if (inner && data?.has_story && !inner.querySelector('.story-badge')) {
      const badge = document.createElement('span');
      badge.className = 'story-badge';
      badge.title = t('Apparaît dans une histoire de famille');
      badge.innerHTML = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><path d="M4 5a2 2 0 012-2h5v16H6a2 2 0 00-2 2V5zm16 0a2 2 0 00-2-2h-5v16h5a2 2 0 012 2V5z"/></svg>';
      inner.appendChild(badge);
    }
  });
}

function watchFacePositions() {
  if (!chartRef.value || faceObserver) return;
  faceObserver = new MutationObserver(applyFacePositions);
  faceObserver.observe(chartRef.value, { childList: true, subtree: true });
  applyFacePositions();
}

// ---- Marche du lien de parenté (?kinship=<personId>) ----------------------
// Arrivée depuis le bouton « Lien de parenté » d'une fiche : on charge le
// plus court chemin moi → personne, puis l'arbre « marche » de carte en
// carte (updateMainId + transition 700 ms) avec la légende de chaque pas.
const kinship = ref(null);
const kinshipStep = ref(0);
let kinshipTimer = null;

const KINSHIP_STEP_MS = 1900;

async function loadKinship(personId) {
  try {
    const { data } = await axios.get(`/people/${personId}/kinship`);
    kinship.value = data;
    if (data.found) startKinshipWalk();
  } catch (e) {
    console.error('Lien de parenté indisponible :', e);
    toast.error(apiError(e, t('Impossible de retrouver le lien de parenté pour le moment.')));
  }
}

// Surbrillance du chemin parcouru : cartes visitées (halo doré) + traits
// entre personnes consécutives. Les liens family-chart portent en __data__
// un id « personne1, personne2[, enfant] » : un segment (a,b) du chemin
// matche le trait qui contient les deux ids. Réappliqué après la transition
// (d3 recrée les éléments à chaque updateTree).
function applyKinshipHighlight() {
  const k = kinship.value;
  if (!k?.found || !chartRef.value) return;
  const visited = k.path.slice(0, kinshipStep.value + 1).map((p) => p.id);
  const segments = visited.slice(1).map((id, i) => [visited[i], id]);

  chartRef.value.querySelectorAll('.card[data-id]').forEach((el) => {
    el.classList.toggle('kinship-glow', visited.includes(el.getAttribute('data-id')));
  });
  chartRef.value.querySelectorAll('path.link').forEach((el) => {
    const linkId = el.__data__?.id || '';
    el.classList.toggle('kinship-link', segments.some(([a, b]) => linkId.includes(a) && linkId.includes(b)));
  });
}

function clearKinshipHighlight() {
  if (!chartRef.value) return;
  chartRef.value.querySelectorAll('.kinship-glow').forEach((el) => el.classList.remove('kinship-glow'));
  chartRef.value.querySelectorAll('.kinship-link').forEach((el) => el.classList.remove('kinship-link'));
}

let kinshipHighlightTimers = [];

function scheduleKinshipHighlight() {
  kinshipHighlightTimers.forEach(clearTimeout);
  // Pendant et après la transition (700 ms) : les éléments sont recréés.
  kinshipHighlightTimers = [150, 800].map((ms) => setTimeout(applyKinshipHighlight, ms));
}

// Vue finale : recentrage sur l'ancêtre commun (apex du chemin) — l'arbre
// montre alors ses DEUX branches (vers moi et vers la personne), toutes
// deux en surbrillance. Quand l'apex est déjà l'extrémité (père direct,
// enfant…), la marche se termine simplement sur la personne.
const kinshipApexView = ref(false);

function finishOnApex() {
  const k = kinship.value;
  if (!k?.found || !chart) return;
  const apex = k.path[k.apex_index];
  if (k.apex_index === k.path.length - 1 || !apex) return;
  kinshipApexView.value = true;
  if (rawById[apex.id]) selectedPerson.value = rawById[apex.id];
  chart.updateMainId(apex.id);
  chart.updateTree({ tree_position: 'main_to_middle' });
  scheduleKinshipHighlight();
}

function focusKinshipStep() {
  const step = kinship.value?.path?.[kinshipStep.value];
  if (!step || !chart) return;
  if (rawById[step.id]) selectedPerson.value = rawById[step.id];
  chart.updateMainId(step.id);
  chart.updateTree({ tree_position: 'main_to_middle' });
  scheduleKinshipHighlight();
  if (kinshipStep.value < kinship.value.path.length - 1) {
    kinshipTimer = setTimeout(() => {
      kinshipStep.value += 1;
      focusKinshipStep();
    }, KINSHIP_STEP_MS);
  } else {
    kinshipTimer = setTimeout(finishOnApex, KINSHIP_STEP_MS);
  }
}

function startKinshipWalk() {
  clearTimeout(kinshipTimer);
  kinshipApexView.value = false;
  kinshipStep.value = 0;
  focusKinshipStep();
}

// « Passer » : va directement à la vue d'ensemble (ancêtre commun, tout
// le chemin en surbrillance) — ou à la personne si l'apex est l'extrémité.
function finishKinshipWalk() {
  clearTimeout(kinshipTimer);
  kinshipStep.value = kinship.value.path.length - 1;
  focusKinshipStep();
  clearTimeout(kinshipTimer);
  finishOnApex();
}

function stopKinship() {
  clearTimeout(kinshipTimer);
  kinshipHighlightTimers.forEach(clearTimeout);
  clearKinshipHighlight();
  kinshipApexView.value = false;
  kinship.value = null;
}

// ---- Tuto de l'arbre (première ouverture, nouveaux comptes) -------------
// « Vous voici » (recentré sur sa carte), « Et voici votre famille » (vue
// d'ensemble), puis la marche du lien de parenté vers l'ancêtre le plus
// lointain qui a une photo.
let resolveTreeReady;
const treeReady = new Promise((resolve) => { resolveTreeReady = resolve; });
let farAncestorCache;
function farAncestor() {
  if (farAncestorCache !== undefined) return farAncestorCache;
  const me = usePage().props?.auth?.user?.person_id;
  let best = null;
  let bestWithPhoto = null;
  const seen = new Set([me]);
  let level = [me];
  for (let depth = 1; level.length && depth < 30; depth++) {
    const next = [];
    level.forEach((id) => {
      const rels = rawById[id]?.rels || {};
      [rels.father, rels.mother].filter((p) => p && rawById[p] && !seen.has(p)).forEach((p) => {
        seen.add(p);
        next.push(p);
        best = { id: p, depth };
        if (rawById[p].data?.avatar_url) bestWithPhoto = { id: p, depth };
      });
    });
    level = next;
  }
  const pick = bestWithPhoto && bestWithPhoto.depth >= 2 ? bestWithPhoto : best;
  farAncestorCache = pick && pick.depth >= 2 ? { id: pick.id, name: rawById[pick.id].data?.name || '' } : null;
  return farAncestorCache;
}
provideTourActions('FamilyTree/Index', {
  ready: () => treeReady,
  count: () => treeNodes.value.length,
  focusSelf: () => {
    const me = usePage().props?.auth?.user?.person_id;
    if (!chart || !rawById[me]) return;
    selectedPerson.value = rawById[me];
    chart.updateMainId(me);
    chart.updateTree({ tree_position: 'main_to_middle', scale: isMobile() ? MOBILE_TREE_SCALE : undefined });
  },
  // Dézoom autour de soi : la famille proche reste reconnaissable (cadrer
  // tout l'arbre d'un coup ne laisse voir que des traits).
  zoomOut: () => {
    const me = usePage().props?.auth?.user?.person_id;
    if (!chart || !rawById[me]) return;
    chart.updateMainId(me);
    chart.updateTree({ tree_position: 'main_to_middle', scale: isMobile() ? 0.55 : 0.45 });
  },
  isPhoneTree: () => phoneTree.value,
  farAncestor: () => (phoneTree.value ? null : farAncestor()),
  walkTo: (id) => loadKinship(id),
});

const phoneTreeRef = ref(null);
const phoneTree = ref(isMobile() && !new URLSearchParams(window.location.search).get('kinship'));
const openOverview = async () => {
  phoneTree.value = false;
  await nextTick();
  loadChart();
};
const closeOverview = () => {
  stopKinship();
  mobileCard.value = false;
  faceObserver?.disconnect();
  chart = null;
  loading.value = true;
  // La vue simple s'ouvre sur la personne regardée dans la toile.
  const id = selectedPerson.value?.id;
  router.replace({ url: id ? `/family-tree?personne=${id}` : '/family-tree', preserveState: true, preserveScroll: true });
  nextTick(() => { phoneTree.value = true; });
};
onMounted(() => { if (!phoneTree.value) loadChart(); });

// Tout l'arbre (centaines de fiches) : chargé seulement pour la grande toile.
async function loadChart() {
  try {
    const response = await axios.get('/family-tree/data');
    treeNodes.value = response.data;
    rawById = Object.fromEntries(treeNodes.value.map(n => [n.id, n]));
  } catch (error) {
    console.error('Erreur lors du chargement de l\'arbre:', error);
    toast.error(apiError(error, t("Impossible de charger l'arbre. Rechargez la page pour réessayer.")));
  } finally {
    loading.value = false;
  }
  // Attendre que v-show révèle le conteneur avant de monter le graphe
  await new Promise(r => requestAnimationFrame(r));
  renderChart();
  watchFacePositions();
  resolveTreeReady();

  const kinshipTarget = new URLSearchParams(window.location.search).get('kinship');
  if (kinshipTarget) loadKinship(kinshipTarget);
}

onBeforeUnmount(() => {
  clearTimeout(kinshipTimer);
  faceObserver?.disconnect();
  faceObserver = null;
  chart = null;
});
</script>

<style>
/* =============================================================================
   Thème family-chart — aligné sur le design « album de famille » (clair + sombre).
   family-chart expose des variables CSS sur .f3 (thème sombre par défaut) : on les
   surcharge. Double sélecteur (.ml-tree.f3 / .ml-tree .f3) pour couvrir les deux
   structures DOM possibles et gagner en spécificité sur les styles de la lib.
   ============================================================================= */
/* Tactile : laisser d3-zoom capter le pan/pinch au lieu du scroll/zoom natif du
   navigateur. Sans touch-action:none, le geste part en défilement de page. */
.ml-tree,
.ml-tree #f3Canvas,
.ml-tree svg.main_svg {
  touch-action: none;
  -webkit-user-select: none;
  user-select: none;
  -webkit-tap-highlight-color: transparent;
}

.ml-tree.f3,
.ml-tree .f3 {
  --male-color: #dbe6ef;
  --female-color: #f3dde3;
  --genderless-color: #e7e5e4;
  --background-color: #ffffff;
  --text-color: #1c1917;
  color: #1c1917;
  font-family: var(--font-sans);
}

/* Liens de filiation / mariage */
.ml-tree .link { stroke: #d6d3d1; }
/* Contour de la personne centrée → doré (accent brand) */
.ml-tree .card-main-outline { stroke: var(--color-brand-500, #f59e0b); stroke-width: 2px; }

/* Marche du lien de parenté : halo doré sur les cartes visitées + traits du
   chemin en surbrillance (les liens ont un stroke inline → !important). */
.ml-tree .card.kinship-glow {
  box-shadow: 0 0 0 3px var(--color-brand-500, #f59e0b), 0 0 22px rgba(245, 158, 11, 0.55);
  border-radius: 10px;
}
.ml-tree path.link.kinship-link {
  stroke: var(--color-brand-500, #f59e0b) !important;
  stroke-width: 3.5px !important;
  filter: drop-shadow(0 0 3px rgba(245, 158, 11, 0.6));
}
/* Texte des cartes en pierre foncée quel que soit le genre */
.ml-tree .card-inner .card-label,
.ml-tree svg.main_svg text { fill: #292524; }

/* Lisibilité des cartes : coins arrondis, ombre douce, photo + texte alignés */
.ml-tree .card-inner { border-radius: 10px; box-shadow: 0 1px 4px rgba(0, 0, 0, 0.14); }
/* Petit livre : la personne apparaît dans une histoire de famille. */
.ml-tree .card-inner { position: relative; }
.ml-tree .story-badge {
  position: absolute; top: 4px; right: 4px; z-index: 2;
  width: 20px; height: 20px; border-radius: 9999px; display: flex; align-items: center; justify-content: center;
  background: var(--color-brand-600); color: #fff; box-shadow: 0 1px 3px rgba(0, 0, 0, 0.25); pointer-events: none;
}
.ml-tree .story-badge svg { width: 12px; height: 12px; }
.ml-tree .card-image-rect {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 6px 10px;
}
/* Photo carrée arrondie, jamais déformée */
.ml-tree .card-image-rect img,
.ml-tree .card-image-rect .person-icon {
  border-radius: 8px;
  object-fit: cover;
  flex-shrink: 0;
}
/* Bloc texte : nom en gras + années plus discrètes */
.ml-tree .card-image-rect .card-label { line-height: 1.25; }
.ml-tree .card-image-rect .card-label > div:first-child { font-weight: 600; font-size: 14px; }
.ml-tree .card-image-rect .card-label > div:last-child { font-size: 12px; opacity: 0.8; }

/* Mobile : cartes agrandies (photo 96px) → texte agrandi d'autant */
@media (max-width: 767px) {
  .ml-tree .card-image-rect .card-label > div:first-child { font-size: 16px; }
  .ml-tree .card-image-rect .card-label > div:last-child { font-size: 13px; }
}

/* --- Dark mode --- */
:root[data-theme='dark'] .ml-tree.f3,
:root[data-theme='dark'] .ml-tree .f3 {
  --male-color: #2b3a44;
  --female-color: #432b33;
  --genderless-color: #3a332a;
  --background-color: #211d17;
  --text-color: #f7f3ec;
  color: #f7f3ec;
}
:root[data-theme='dark'] .ml-tree .link { stroke: #4d453a; }
:root[data-theme='dark'] .ml-tree .card-inner .card-label,
:root[data-theme='dark'] .ml-tree svg.main_svg text { fill: #f0ebe2; }
</style>
