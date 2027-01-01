<template>
  <Head :title="album.name" />
  <AppLayout>
    <!-- ================= Héro pleine largeur =================
         Fond : photo ou vidéo de l'album choisie (« Fond du titre ») ; sinon
         carte centrée sur la géolocalisation de l'album ; à défaut la photo
         de couverture ; à défaut un dégradé brand. Titre blanc sur voile
         sombre (photo, vidéo), noir sur voile clair (carte, dégradé). -->
    <div class="relative" :class="album.hero ? 'h-64 sm:h-[420px]' : 'h-56 sm:h-[340px]'">
      <template v-if="album.hero">
        <!-- Vidéo : extrait muet en boucle ; image fixe s'il n'est pas prêt
             ou si l'appareil demande moins d'animations / de données. -->
        <video
          v-if="album.hero.type === 'video' && album.hero.src && heroVideoPlays"
          class="absolute inset-0 w-full h-full object-cover"
          :src="album.hero.src"
          :poster="album.hero.poster"
          autoplay
          muted
          loop
          playsinline
          disablepictureinpicture
          aria-hidden="true"
        ></video>
        <div
          v-else
          class="absolute inset-0 bg-cover bg-center"
          :style="{ backgroundImage: `url(${album.hero.type === 'video' ? album.hero.poster : album.hero.src})` }"
        ></div>
      </template>
      <div v-else-if="album.hero_location" ref="heroMapEl" class="absolute inset-0 z-0"></div>
      <div
        v-else-if="album.cover_url"
        class="absolute inset-0 bg-cover bg-center"
        :style="{ backgroundImage: `url(${album.cover_url})` }"
      ></div>
      <div v-else class="absolute inset-0 bg-linear-to-br from-surface-200 to-page"></div>

      <!-- Voile de lisibilité (plus dense en bas, sous le titre) -->
      <div
        class="absolute inset-0 z-10 pointer-events-none bg-linear-to-b"
        :class="heroLight ? 'from-page/0 via-page/20 to-page' : 'from-black/30 via-black/5 to-black/75'"
      ></div>

      <!-- Retour (téléphone : en haut à gauche, comme une app) -->
      <Link
        href="/albums"
        class="sm:hidden absolute top-3 left-4 z-20 inline-flex items-center justify-center w-10 h-10 rounded-chip bg-page/90 backdrop-blur text-surface-900"
        :aria-label="$t('Retour aux albums')"
      >
        <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24" aria-hidden="true"><path d="M15 19l-7-7 7-7" /></svg>
      </Link>

      <!-- Actions flottantes (téléphone : partage et ⋯ seulement, le
           diaporama vit dans la barre sous le héro) -->
      <!-- z-30 : au-dessus du bloc titre (z-20, posé après dans la page et large
           comme l'en-tête) — sinon le menu ⋯ qui se déroule passe dessous et
           ses derniers choix (Géolocaliser, Modifier…) ne reçoivent plus le clic. -->
      <div class="absolute top-3 right-4 sm:top-5 sm:right-8 z-30 flex items-center gap-2.5">
        <button
          v-if="canContribute"
          type="button"
          class="hidden sm:inline-flex items-center gap-2 px-4 py-2 rounded-chip bg-action text-sm font-semibold text-white shadow-warm-md hover:bg-action-hover transition"
          @click="showAddMediaModal = true"
        >
          <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.4" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" d="M12 5v14M5 12h14" /></svg>
          {{ $t('Ajouter des photos') }}
        </button>
        <button
          v-if="hasPlayableMedia"
          @click="startSlideshow"
          class="hidden sm:inline-flex items-center gap-2 px-4 py-2 rounded-chip bg-page/90 backdrop-blur text-sm font-semibold text-surface-900 hover:bg-page transition"
        >
          <svg class="w-3.5 h-3.5" fill="currentColor" viewBox="0 0 24 24"><path d="M8 5v14l11-7z" /></svg>
          {{ $t('Diaporama') }}
        </button>
        <Link
          v-if="bookPages > 0"
          :href="`/albums/${album.id}/livre`"
          class="hidden sm:inline-flex items-center gap-2 px-4 py-2 rounded-chip bg-page/90 backdrop-blur text-sm font-semibold text-surface-900 hover:bg-page transition"
        >
          <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 6.5C10 5 7 4.5 4 5v13c3-.5 6 0 8 1.5 2-1.5 5-2 8-1.5V5c-3-.5-6 0-8 1.5zm0 0V19.5" /></svg>
          {{ $t('Feuilleter l’album') }}
        </Link>
        <Link
          :href="storyHref"
          class="hidden sm:inline-flex items-center gap-2 px-4 py-2 rounded-chip bg-page/90 backdrop-blur text-sm font-semibold text-surface-900 hover:bg-page transition"
        >
          <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 5a2 2 0 012-2h5v16H6a2 2 0 00-2 2V5zm16 0a2 2 0 00-2-2h-5v16h5a2 2 0 012 2V5z" /></svg>
          {{ story ? $t('Lire l’histoire') : $t('Raconter l’histoire') }}
        </Link>
        <button
          v-if="isOwner"
          @click="showSharePanel = !showSharePanel"
          class="inline-flex items-center justify-center w-10 h-10 rounded-chip bg-page/90 backdrop-blur text-surface-900 hover:bg-page transition"
          :title="$t('Partager')"
          :aria-label="$t('Partager')"
        >
          <svg class="w-4.5 h-4.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8.684 13.342C8.886 12.938 9 12.482 9 12c0-.482-.114-.938-.316-1.342m0 2.684a3 3 0 110-2.684m0 2.684l6.632 3.316m-6.632-6l6.632-3.316m0 0a3 3 0 105.367-2.684 3 3 0 00-5.367 2.684zm0 9.316a3 3 0 105.368 2.684 3 3 0 00-5.368-2.684z" />
          </svg>
        </button>
        <!-- Menu : toujours là pour le propriétaire (un album vide se modifie et se supprime aussi)
             et pour qui peut y contribuer (album ouvert aux contributions). -->
        <div v-if="isOwner || canContribute || hasMedia" class="relative" ref="actionsMenuRef">
          <button
            @click="showActionsMenu = !showActionsMenu"
            class="inline-flex items-center justify-center w-10 h-10 rounded-chip bg-page/90 backdrop-blur text-surface-900 hover:bg-page transition"
            :title="$t('Plus d\'actions')"
            :aria-label="$t('Plus d\'actions')"
          >
            <svg class="w-5 h-5" fill="currentColor" viewBox="0 0 24 24">
              <circle cx="12" cy="5" r="1.6" /><circle cx="12" cy="12" r="1.6" /><circle cx="12" cy="19" r="1.6" />
            </svg>
          </button>
          <div v-show="showActionsMenu" class="dropdown top-full w-56">
            <button v-if="canContribute" @click="openFromMenu(() => showAddMediaModal = true)" class="dropdown-item w-full text-left flex items-center gap-2.5">
              <svg class="w-4 h-4 text-surface-400" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-width="2" d="M12 4v16m8-8H4" /></svg>
              {{ $t('Ajouter des photos') }}
            </button>
            <button v-if="hasMedia" @click="openFromMenu(toggleSelectionMode)" class="dropdown-item w-full text-left flex items-center gap-2.5">
              <svg class="w-4 h-4 text-surface-400" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4" /></svg>
              {{ selectionMode ? $t('Terminer la sélection') : $t('Sélectionner') }}
            </button>
            <button v-if="isOwner && album.hero" @click="openFromMenu(() => setHero(null))" class="dropdown-item w-full text-left flex items-center gap-2.5">
              <svg class="w-4 h-4 text-surface-400" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15" /></svg>
              {{ $t('Fond du titre par défaut') }}
            </button>
            <button v-if="pendingFacesCount > 0" @click="openFromMenu(() => unidentifiedOnly = !unidentifiedOnly)" class="dropdown-item w-full text-left flex items-center gap-2.5">
              <svg class="w-4 h-4 text-surface-400" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z" /></svg>
              {{ unidentifiedOnly ? $t('Toutes les photos') : $t('Visages à identifier (:count)', { count: pendingFacesCount }) }}
            </button>
            <button v-if="hasMedia && (isOwner || canContribute)" @click="openFromMenu(() => showHelp = true)" class="dropdown-item w-full text-left flex items-center gap-2.5">
              <svg class="w-4 h-4 text-surface-400" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 8l9 6 9-6M5 5h14a2 2 0 012 2v10a2 2 0 01-2 2H5a2 2 0 01-2-2V7a2 2 0 012-2z" /></svg>
              {{ $t('Demander de l’aide') }}
            </button>
            <button v-if="hasMedia" @click="openFromMenu(() => showParticipants = true)" class="dropdown-item w-full text-left flex items-center gap-2.5">
              <svg class="w-4 h-4 text-surface-400" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0z" /></svg>
              {{ $t('Qui était là ?') }}
            </button>
            <button v-if="canEditTimeline" @click="openFromMenu(() => momentTarget = 'album')" class="dropdown-item w-full text-left flex items-center gap-2.5">
              <svg class="w-4 h-4 text-surface-400" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 12h16M8 8v8M16 8v8" /><circle cx="8" cy="12" r="1.5" fill="currentColor" /><circle cx="16" cy="12" r="1.5" fill="currentColor" /></svg>
              {{ $t('Rattacher à un moment') }}
            </button>
            <button v-if="canGeolocate" @click="openFromMenu(() => showGeolocateModal = true)" class="dropdown-item w-full text-left flex items-center gap-2.5">

              <svg class="w-4 h-4 text-surface-400" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17.657 16.657L13.414 20.9a1.998 1.998 0 01-2.827 0l-4.244-4.243a8 8 0 1111.314 0z" /><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 11a3 3 0 11-6 0 3 3 0 016 0z" /></svg>
              {{ $t('Géolocaliser') }}
            </button>
            <button v-if="isOwner" @click="openFromMenu(() => showEditModal = true)" class="dropdown-item w-full text-left flex items-center gap-2.5">
              <svg class="w-4 h-4 text-surface-400" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z" /></svg>
              {{ $t('Modifier') }}
            </button>
            <template v-if="isOwner">
              <hr class="dropdown-divider" />
              <button @click="openFromMenu(deleteAlbum)" class="dropdown-item w-full text-left flex items-center gap-2.5 text-red-600 dark:text-red-400 hover:bg-red-50 dark:hover:bg-red-500/10">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" /></svg>
                {{ $t('Supprimer l\'album') }}
              </button>
            </template>
          </div>
        </div>
      </div>

      <!-- Titre + retour (bas gauche) -->
      <div class="absolute left-4 right-4 sm:left-8 sm:right-8 bottom-4 sm:bottom-6 z-20 flex items-center gap-4">
        <Link
          href="/albums"
          class="hidden sm:inline-flex items-center justify-center w-11 h-11 rounded-full border backdrop-blur-sm transition shrink-0"
          :class="heroLight ? 'bg-page/70 border-surface-400 text-surface-900 hover:bg-page' : 'bg-snow/15 border-snow/35 text-snow hover:bg-snow/30'"
          :title="$t('Retour aux albums')"
          :aria-label="$t('Retour aux albums')"
        >
          <svg class="w-4.5 h-4.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7" />
          </svg>
        </Link>
        <div class="min-w-0">
          <div class="text-sm font-medium" :class="heroLight ? 'text-surface-600' : 'text-snow/75'">
            <template v-if="album.theme && album.theme !== 'moment'">{{ themeLabel(album.theme) }}</template>
            <template v-else>{{ $t('Albums') }}</template>
          </div>
          <h1
            class="font-display text-[28px] leading-tight sm:text-5xl font-bold line-clamp-2"
            :class="heroLight ? 'text-surface-900' : 'text-snow [text-shadow:0_2px_12px_rgba(23,20,15,0.55)]'"
          >
            {{ albumTr.text(album.name) }}
          </h1>
          <div class="mt-1.5 flex items-center gap-3 text-sm" :class="heroLight ? 'text-surface-700' : 'text-snow/85'">
            <span class="shrink-0">{{ [contentText, period].filter(Boolean).join(' · ') }}</span>
            <span
              class="inline-flex items-center shrink-0 px-2.5 py-0.5 rounded-chip text-xs font-medium border"
              :title="audience.title"
              :class="heroLight ? 'bg-page/70 border-surface-400 text-surface-900' : 'bg-snow/20 border-snow/30 text-snow'"
            >
              {{ audience.label }}
            </span>
            <span v-if="album.description" class="hidden sm:inline truncate">{{ albumTr.text(album.description) }}</span>
            <TranslateButton :tr="albumTr" class="shrink-0" />
          </div>
          <!-- Dernier ajout ou retrait de photo, ou dernière modification de l'album -->
          <p v-if="album.content_updated_at" class="mt-1 text-xs" :class="heroLight ? 'text-surface-600' : 'text-snow/75'">
            {{ $t('Mis à jour le :date', { date: formatLongDate(album.content_updated_at) }) }}
          </p>
        </div>
      </div>
    </div>

    <!-- Moments de frise dont l'album est la galerie : la frise s'ouvre sur eux -->
    <div v-if="moments.length" class="hidden px-4 sm:px-8 pt-3 sm:flex flex-wrap items-center gap-2 text-sm">
      <span class="text-surface-500">{{ $t('Sur la frise :') }}</span>
      <Link
        v-for="m in moments"
        :key="m.id"
        :href="momentUrl(m.person.id, m.id)"
        class="inline-flex max-w-full items-center gap-1 rounded-chip border border-surface-200 bg-white px-3 py-1 text-surface-800 hover:border-brand-300 hover:text-brand-700 dark:hover:text-brand-300"
      >
        <span class="truncate">« {{ m.title }} »</span>
        <span class="shrink-0 text-surface-500">— {{ m.person.name }}<template v-if="m.date">, {{ m.date.substring(0, 4) }}</template></span>
      </Link>
    </div>

    <!-- Téléphone : deux grands boutons, puis le reste sur UNE ligne qui
         défile : les photos doivent arriver tout de suite. La sélection est
         dans le menu ⋯ -->
    <div v-if="hasMedia" class="sm:hidden pt-3 pb-1">
      <div class="px-4 flex gap-2">
        <button
          v-if="hasPlayableMedia"
          type="button"
          class="flex-1 h-12 rounded-2xl bg-action text-white text-[15px] font-bold flex items-center justify-center gap-1.5"
          @click="startSlideshow"
        >
          <svg class="w-4 h-4" fill="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path d="M8 5v14l11-7z" /></svg>
          {{ $t('Diaporama') }}
        </button>
        <button
          v-if="canContribute"
          type="button"
          class="flex-1 h-12 rounded-2xl border bg-white border-surface-300 text-surface-900 text-[15px] font-bold flex items-center justify-center gap-1.5"
          @click="showAddMediaModal = true"
        >
          <svg class="w-4 h-4 text-brand-600" fill="none" stroke="currentColor" stroke-width="2.4" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" d="M12 5v14M5 12h14" /></svg>
          {{ $t('Ajouter') }}
        </button>
      </div>
      <div class="mt-2.5 px-4 flex gap-2 overflow-x-auto [scrollbar-width:none]">
        <Link v-if="bookPages > 0" :href="`/albums/${album.id}/livre`" class="album-chip">
          <svg class="w-4 h-4 text-brand-600 dark:text-brand-400 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 6.5C10 5 7 4.5 4 5v13c3-.5 6 0 8 1.5 2-1.5 5-2 8-1.5V5c-3-.5-6 0-8 1.5zm0 0V19.5" /></svg>
          {{ $t('Feuilleter l’album') }}
        </Link>
        <Link v-if="story" :href="storyHref" class="album-chip">
          <svg class="w-4 h-4 text-brand-600 dark:text-brand-400 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 5a2 2 0 012-2h5v16H6a2 2 0 00-2 2V5zm16 0a2 2 0 00-2-2h-5v16h5a2 2 0 012 2V5z" /></svg>
          {{ $t('Lire l’histoire') }}
        </Link>
        <Link v-if="pendingFacesCount > 0" :href="`/quests/faces?album=${album.id}`" class="album-chip">
          <span class="inline-flex items-center justify-center min-w-5 h-5 px-1 rounded-chip text-[11px] font-bold bg-brand-100 text-brand-800">{{ pendingFacesCount > 999 ? '999+' : pendingFacesCount }}</span>
          {{ $t('Qui est-ce ?') }}
        </Link>
        <button v-if="participantsPreview.length || isOwner" type="button" class="album-chip" @click="showParticipants = true">
          <svg class="w-4 h-4 text-brand-600 dark:text-brand-400 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><circle cx="9" cy="8" r="3.5" /><circle cx="17" cy="10" r="2.5" /><path d="M3 19a6 6 0 0112 0M15 19a4 4 0 016 0" /></svg>
          {{ $t('Qui était là ?') }}<span v-if="participantsPreview.length" class="font-normal text-surface-500">{{ participantsPreview.length }}</span>
        </button>
        <Link v-for="m in moments" :key="m.id" :href="momentUrl(m.person.id, m.id)" class="album-chip">
          <svg class="w-4 h-4 text-brand-600 dark:text-brand-400 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" d="M4 12h16M8 8v8M16 8v8" /></svg>
          <span class="max-w-52 truncate">{{ m.title }}<span class="font-normal text-surface-500"> · {{ m.person.name }}</span></span>
        </Link>
        <Link v-if="!story" :href="storyHref" class="album-chip">
          <svg class="w-4 h-4 text-brand-600 dark:text-brand-400 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 5a2 2 0 012-2h5v16H6a2 2 0 00-2 2V5zm16 0a2 2 0 00-2-2h-5v16h5a2 2 0 012 2V5z" /></svg>
          {{ $t('Raconter l’histoire') }}
        </Link>
      </div>
    </div>

    <!-- Bandeau du mode sélection (téléphone : fixé en bas, sous le pouce ;
         desktop : collant sous la nav) -->
    <div
      v-if="selectionMode"
      class="fixed inset-x-0 bottom-0 z-50 pb-[env(safe-area-inset-bottom)] sm:pb-3 sm:static sm:sticky sm:top-16 sm:z-30 sm:inset-auto
             flex flex-col sm:flex-row sm:flex-wrap sm:items-center gap-2 sm:gap-3 bg-action px-4 sm:px-8 py-3 text-white shadow-md"
    >
      <span class="font-medium">
        {{ $tc(':count sélectionné|:count sélectionnés', selectedMediaIds.length) }}
      </span>
      <div class="flex flex-nowrap sm:flex-wrap items-center gap-2 sm:ml-auto overflow-x-auto -mx-4 px-4 sm:mx-0 sm:px-0 sm:overflow-visible [&>button]:shrink-0 [&>button]:whitespace-nowrap">
        <button
          v-if="selectedMediaIds.length > 0 && selectedMediaIds.length <= 24"
          @click="showMakeMoment = true"
          class="inline-flex items-center px-3 py-1.5 rounded-md text-sm font-semibold bg-white text-brand-700 hover:bg-brand-50 transition"
        >
          {{ $t('Créer un moment') }}
        </button>
        <button
          v-if="canEditTimeline && selectedForMoment.length > 0 && selectedForMoment.length <= 24"
          @click="momentTarget = 'selection'"
          class="inline-flex items-center px-3 py-1.5 rounded-md text-sm font-semibold bg-white text-brand-700 hover:bg-brand-50 transition"
        >
          {{ $t('Ajouter à un moment') }}
        </button>
        <button
          v-if="selectedMediaIds.length === 1"
          @click="editSelected"
          class="inline-flex items-center px-3 py-1.5 rounded-md text-sm font-semibold bg-white text-brand-700 hover:bg-brand-50 transition"
        >
          {{ $t('Éditer') }}
        </button>
        <button
          v-if="selectedMediaIds.length === 1 && isOwner"
          @click="setAsCover"
          class="inline-flex items-center px-3 py-1.5 rounded-md text-sm font-semibold bg-white text-brand-700 hover:bg-brand-50 transition"
        >
          {{ $t('Couverture') }}
        </button>
        <button
          v-if="isOwner && selectedHeroCandidate"
          @click="chooseHero(selectedHeroCandidate)"
          class="inline-flex items-center px-3 py-1.5 rounded-md text-sm font-semibold bg-white text-brand-700 hover:bg-brand-50 transition"
        >
          {{ $t('Fond du titre') }}
        </button>
        <button
          v-if="isOwner && selectedToPin.length > 0"
          @click="pinSelected(true)"
          class="inline-flex items-center px-3 py-1.5 rounded-md text-sm font-semibold bg-white text-brand-700 hover:bg-brand-50 transition"
          :title="$t('En tête de l\'album, dans l\'ordre où vous les avez cochées')"
        >
          ★ {{ $t('À la une (:count)', { count: selectedToPin.length }) }}
        </button>
        <button
          v-if="isOwner && selectedPinned.length > 0"
          @click="pinSelected(false)"
          class="inline-flex items-center px-3 py-1.5 rounded-md text-sm font-semibold bg-white text-brand-700 hover:bg-brand-50 transition"
        >
          {{ $t('Retirer de la une (:count)', { count: selectedPinned.length }) }}
        </button>
        <button
          v-if="removableSelectedIds.length > 0"
          @click="removeSelectedMedia"
          class="inline-flex items-center px-3 py-1.5 rounded-md text-sm font-semibold bg-white text-red-600 hover:bg-red-50 transition"
        >
          {{ $t('Retirer (:count)', { count: removableSelectedIds.length }) }}
        </button>
        <button
          @click="toggleSelectionMode"
          class="inline-flex items-center px-3 py-1.5 rounded-md text-sm font-medium bg-white/15 hover:bg-white/25 transition"
        >
          {{ $t('Terminer') }}
        </button>
      </div>
    </div>

    <!-- Share Panel -->
    <BaseModal v-if="showSharePanel" :title="$t('Partager l’album')" max-width="lg" @close="showSharePanel = false">
      <SharePanel
        :album="album"
        :is-owner="album.is_owner !== false"
        @updated="handleAlbumUpdated"
      />
    </BaseModal>

    <!-- Diaporama plein écran -->
    <FullscreenSlideshow
      ref="slideshowEl"
      :slides="slideshowSlides"
      :shuffle="!travels && !bestOnly"
      :travel="travels"
      :title="album.name"
      ken-burns
    />
    <!-- Gros album : trois minutes choisies, ou tout -->
    <BottomSheet :open="askSlideshow" @close="askSlideshow = false">
      <div class="pt-2 pb-2 space-y-2.5">
        <h2 class="font-display text-xl font-bold text-surface-900">{{ $t('Quel diaporama ?') }}</h2>
        <button type="button" class="w-full rounded-2xl bg-action hover:bg-action-hover text-white text-left px-4 py-3.5 transition" @click="playSlideshow(true)">
          <span class="block text-base font-bold">{{ $t('Les plus belles') }}</span>
          <span class="block text-sm text-white/90">{{ pinnedCount ? $t('Les favorites (★) et les meilleurs moments, environ :minutes minutes', { minutes: bestMinutes }) : $t('Les meilleurs moments dans l’ordre, environ :minutes minutes', { minutes: bestMinutes }) }}</span>
        </button>
        <button type="button" class="w-full rounded-2xl border border-surface-300 bg-white hover:bg-surface-50 text-surface-900 text-left px-4 py-3.5 transition" @click="playSlideshow(false)">
          <span class="block text-base font-bold">{{ $t('Tout l’album') }}</span>
          <span class="block text-sm text-surface-600">{{ contentText }}, {{ $t('environ :minutes minutes', { minutes: allMinutes }) }}</span>
        </button>
      </div>
    </BottomSheet>

    <!-- Visages à identifier : seules ces photos -->
    <div
      v-if="unidentifiedOnly"
      class="flex items-center gap-3 px-4 sm:px-8 py-3 bg-surface-50 border-b border-surface-200"
    >
      <span class="text-sm text-surface-800">
        <Trans text=":count photos avec des visages à identifier · touchez-en une pour nommer" v-if="albumMedia.length > 1">
          <template #count><strong>{{ albumMedia.length }}</strong></template>
        </Trans>
        <Trans v-else text=":count photo avec des visages à identifier · touchez-en une pour nommer">
          <template #count><strong>{{ albumMedia.length }}</strong></template>
        </Trans>
      </span>
      <button type="button" class="ml-auto text-sm font-medium text-brand-700 hover:text-brand-900 shrink-0" @click="unidentifiedOnly = false">
        {{ $t('Tout l’album') }}
      </button>
    </div>

    <!-- Étape choisie sur la carte-trajet : seuls ses médias -->
    <div
      v-if="placeFilter"
      class="flex flex-wrap items-center gap-3 px-4 sm:px-8 py-3 bg-surface-50 border-b border-surface-200"
    >
      <span class="inline-flex h-7 w-7 items-center justify-center rounded-full bg-amber-500 text-sm font-bold text-snow">{{ placeFilter.index }}</span>
      <span class="text-sm text-surface-800">
        <Trans text="Étape :index · :label" :values="{ index: placeFilter.index }">
          <template #label><strong>{{ placeFilter.label }}</strong></template>
        </Trans>
        <span class="text-surface-500">({{ $tc(':count média|:count médias', placeFilter.media_ids.length) }})</span>
      </span>
      <button type="button" class="ml-auto text-sm font-medium text-brand-700 hover:text-brand-900" @click="placeFilter = null">
        {{ $t('Tout l’album') }}
      </button>
    </div>

    <!-- « Tout voir » d'un bloc du thème : seuls ces médias -->
    <div
      v-if="idsFilter"
      class="flex flex-wrap items-center gap-3 px-4 sm:px-8 py-3 bg-surface-50 border-b border-surface-200"
    >
      <span class="text-sm text-surface-800">
        <strong>{{ idsFilter.label }}</strong>
        <span class="text-surface-500"> ({{ $tc(':count média|:count médias', albumMedia.length) }})</span>
      </span>
      <button type="button" class="ml-auto text-sm font-medium text-brand-700 hover:text-brand-900" @click="idsFilter = null">
        {{ $t('Tout l’album') }}
      </button>
    </div>

    <!-- ================= Album à thème : mis en avant ================= -->
    <template v-if="showHighlights">
      <AlbumHighlights
        :highlights="album.highlights"
        :media="album.media"
        :can-edit="!!album.can_edit"
        @open="openFromHighlights"
        @filter="filterTo"
        @edit-role="editRole"
      />
      <h2 class="px-4 sm:px-8 pt-8 sm:pt-10 pb-3 font-display text-xl sm:text-2xl font-semibold text-surface-900">
        {{ album.theme === 'mariage' ? $t('Toute la journée') : $t('Toutes les photos') }}
        <span class="font-sans text-[13px] font-normal text-surface-500 ml-1">{{ $tc(':count média|:count médias', album.media_count || 0) }}</span>
      </h2>
    </template>

    <!-- ================= Galerie mosaïque pleine largeur ================= -->
    <div v-if="album.media && album.media.length > 0" id="album-grid" :class="selectionMode ? 'max-sm:pb-28' : ''">
    <!-- Une ligne par époque ; les petites (trois photos au plus) se partagent la leur -->
    <div v-for="row in shownRows" :key="row[0].key" :class="row.length > 1 ? 'grid grid-cols-2 sm:grid-cols-4 lg:grid-cols-6' : ''">
    <section v-for="group in row" :key="group.key" :class="row.length > 1 ? SMALL[group.total].span : ''">
    <!-- Album de plusieurs époques : ses photos rangées par année -->
    <h3 v-if="group.title" class="pt-7 pb-2 font-hand text-2xl sm:text-3xl text-surface-900" :class="row.length > 1 ? 'px-3 sm:px-4 truncate' : 'px-4 sm:px-8'">
      {{ group.title }}
      <span v-if="row.length === 1" class="font-sans text-[13px] text-surface-500 ml-1">{{ $tc(':count média|:count médias', group.total) }}</span>
    </h3>
    <div
      class="grid auto-rows-[124px] sm:auto-rows-[200px] xl:auto-rows-[230px] grid-flow-dense gap-0.5 sm:gap-1 p-0.5 sm:p-1"
      :class="[row.length > 1 ? SMALL[group.total].cols : 'grid-cols-2 sm:grid-cols-4 lg:grid-cols-6', group.title ? '' : 'mt-2 sm:mt-0']"
    >
      <div
        v-for="{ media, index, place } in group.items"
        :key="media.id"
        class="relative"
        :class="group.total <= 3 ? '' : mosaicSpan(place)"
      >
        <span
          v-if="isOwner && isPinned(media)"
          class="absolute top-1.5 right-1.5 z-10 pointer-events-none rounded-chip bg-black/55 px-1.5 text-xs text-amber-300"
          :title="$t('À la une')"
        >★</span>
        <MediaCard
          :media="media"
          fill
          :selectable="selectionMode"
          :is-selected="isSelected(media.id)"
          @click="(m, event) => handleMediaClick(media, index, event)"
          @toggle-selection="(m, event) => applySelection(media, index, event)"
        />
      </div>
    </div>
    </section>
    </div>
    </div>

    <!-- Empty State (v-else de la galerie : rien entre les deux) -->
    <div v-else class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-12">
      <div class="leaf text-center py-16">
        <svg class="mx-auto h-16 w-16 text-surface-300" fill="none" stroke="currentColor" viewBox="0 0 24 24">
          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z" />
        </svg>
        <h3 class="mt-4 text-lg font-medium text-surface-900">{{ $t('Aucun média') }}</h3>
        <p class="mt-2 text-surface-500">{{ $t('Ajoutez des photos et vidéos à cet album.') }}</p>
        <button
          v-if="canContribute"
          @click="showAddMediaModal = true"
          class="mt-6 inline-flex items-center px-4 py-2 text-sm font-medium text-brand-600 bg-brand-50 dark:bg-brand-500/10 rounded-lg hover:bg-brand-100 dark:hover:bg-brand-500/20"
        >
          <svg class="w-5 h-5 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" />
          </svg>
          {{ $t('Ajouter des photos') }}
        </button>
        <div v-if="isOwner" class="mt-3">
          <button type="button" class="text-sm text-red-600 dark:text-red-400 hover:underline" @click="deleteAlbum">
            {{ $t('Supprimer cet album vide') }}
          </button>
        </div>
      </div>
    </div>

    <!-- Suite de la galerie : chargée en approchant du bas -->
    <div v-if="shownMedia.length < albumMedia.length" ref="moreEl" class="py-6 text-center">
      <button type="button" class="btn-secondary" @click="showMore">
        {{ $t('Afficher la suite (:count)', { count: albumMedia.length - shownMedia.length }) }}
      </button>
    </div>

    <AlbumHelpModal v-if="showHelp" :album-id="album.id" @close="showHelp = false" />

    <!-- Fond du titre : début de l'extrait vidéo -->
    <BaseModal v-if="heroVideoChoice" :title="$t('Vidéo en fond du titre')" max-width="md" @close="heroVideoChoice = null">
      <div class="px-6 py-5 space-y-3">
        <p class="text-sm text-surface-600">
          {{ $t('Un extrait muet d’environ 25 secondes tournera en boucle derrière le titre. À partir de quel moment de la vidéo ?') }}
        </p>
        <label class="block text-sm font-medium text-surface-800">
          {{ $t('Début (en secondes)') }}
          <input
            v-model.number="heroVideoStart"
            type="number"
            min="0"
            :max="heroVideoChoice.duration ? Math.floor(heroVideoChoice.duration) - 1 : undefined"
            class="mt-1 w-32 rounded-lg border-surface-300 text-sm"
          />
        </label>
        <p v-if="heroVideoChoice.duration" class="text-xs text-surface-500">{{ $t('La vidéo dure :duration.', { duration: formatDuration(heroVideoChoice.duration) }) }}</p>
      </div>
      <template #footer>
        <button class="px-4 py-2 text-sm rounded-lg text-surface-700 hover:bg-surface-100" @click="heroVideoChoice = null">{{ $t('Annuler') }}</button>
        <button class="px-4 py-2 text-sm font-semibold rounded-lg bg-action text-white hover:bg-action-hover" @click="setHero(heroVideoChoice, heroVideoStart)">
          {{ $t('Utiliser cet extrait') }}
        </button>
      </template>
    </BaseModal>

    <!-- Modals -->
    <AlbumFormModal
      v-if="showEditModal"
      :album="album"
      @close="showEditModal = false"
      @saved="handleAlbumUpdated"
    />

    <MediaPickerModal
      v-if="showAddMediaModal"
      :album-id="album.id"
      :exclude-media-ids="albumMediaIds"
      @close="showAddMediaModal = false"
      @added="handleMediaAdded"
    />

    <GeolocatePickerModal
      v-if="showGeolocateModal"
      :title="$t('Géolocaliser « :name »', { name: album.name })"
      :description="isOwner
        ? $t('Cliquez sur la carte pour situer toutes les photos de cet album. Pratique quand la localisation d\'origine a été perdue à l\'import.')
        : $tc('Cliquez sur la carte pour situer l’élément de l’album qui n’a pas encore de lieu. Les lieux déjà posés ne changent pas.|Cliquez sur la carte pour situer les :count éléments de l’album qui n’ont pas encore de lieu. Les lieux déjà posés ne changent pas.', album.unlocated_count || 0)"
      :apply-label="isOwner ? $t('Appliquer à l\'album') : $t('Situer ces éléments')"
      :saving="geolocating"
      :error-message="geolocateError"
      @close="showGeolocateModal = false"
      @apply="applyAlbumGeolocation"
    />
      <AlbumParticipantsModal
      v-if="showParticipants"
      :album-id="album.id"
      :album-name="album.name"
      @close="showParticipants = false"
      @saved="router.reload({ only: ['album'] })"
    />
    <AlbumRoleModal
      v-if="roleEdit"
      :album-id="album.id"
      :role="roleEdit.role"
      :title="roleEdit.title"
      :selected="roleEdit.people"
      :suggestions="album.highlights?.candidates || []"
      @close="roleEdit = null"
      @saved="router.reload({ only: ['album'], preserveScroll: true })"
    />
    <!-- Rattacher l'album, ou la sélection, à un moment de la frise d'une personne -->
    <AddToMomentModal
      :open="!!momentTarget"
      :album-id="momentTarget === 'album' ? album.id : null"
      :media-ids="momentTarget === 'selection' ? selectedForMoment : []"
      :suggested-people="momentSuggestions"
      :title="momentTarget === 'album' ? $t('Rattacher l’album à un moment') : $t('Ajouter à un moment')"
      @close="momentTarget = null"
      @added="router.reload({ only: ['moments'], preserveScroll: true })"
    />
    <MomentFromPhotos
      :open="showMakeMoment"
      :photos="selectedPhotosForMoment"
      :prefill="{ title: album.name, latitude: album.hero_location?.latitude ?? null, longitude: album.hero_location?.longitude ?? null }"
      @close="showMakeMoment = false"
      @saved="toggleSelectionMode"
    />
  </AppLayout>
</template>

<script setup>
import TranslateButton from '@/Components/TranslateButton.vue';
import { useContentTranslation } from '@/Composables/useContentTranslation';
import { escapeHtml } from '@/utils/html';
import { ref, computed, watch, nextTick, onMounted, onBeforeUnmount, defineAsyncComponent } from 'vue';
import { Head, Link, router, usePage, useRemember } from '@inertiajs/vue3';
import axios from 'axios';
import { albumAudience, albumPeriod } from '@/utils/albumInfo';
import AppLayout from '@/Layouts/AppLayout.vue';
import MediaCard from '@/Components/MediaCard.vue';
import AlbumFormModal from '@/Components/AlbumFormModal.vue';
import SharePanel from '@/Components/SharePanel.vue';
import MediaPickerModal from '@/Components/MediaPickerModal.vue';
import FullscreenSlideshow from '@/Components/FullscreenSlideshow.vue';
import BottomSheet from '@/Components/BottomSheet.vue';
import { bestPhotos, BEST_COUNT } from '@/utils/bestPhotos';
import BaseModal from '@/Components/BaseModal.vue';
import { formatDuration, formatLongDate, formatMediaDate } from '@/utils/format';
import { yearGroups } from '@/utils/albumYears';
import AlbumHelpModal from '@/Components/AlbumHelpModal.vue';
import { usePhotoSwipe } from '@/Composables/usePhotoSwipe';
import { useToast } from '@/Composables/useToast';
import { useConfirm } from '@/Composables/useConfirm';
import { slideUrl, thumbnailUrl as smallThumbUrl } from '@/utils/media';
import AlbumParticipantsModal from '@/Components/AlbumParticipantsModal.vue';
import AlbumHighlights from '@/Components/AlbumHighlights.vue';
import AlbumRoleModal from '@/Components/AlbumRoleModal.vue';
import { themeEmoji, themeLabel } from '@/utils/albumThemes';
import MomentFromPhotos from '@/Components/MomentFromPhotos.vue';
import AddToMomentModal from '@/Components/AddToMomentModal.vue';
import { momentUrl } from '@/utils/momentLink';
import PersonAvatar from '@/Components/PersonAvatar.vue';
import Trans from '@/Components/Trans.vue';
import { t, tc } from '@/i18n';

// Chargé à l'ouverture seulement : la carte embarque Leaflet (~45 ko gzip).
const GeolocatePickerModal = defineAsyncComponent(() => import('@/Components/GeolocatePickerModal.vue'));

const props = defineProps({
  album: {
    type: Object,
    required: true,
  },
  // Histoire tirée de l'album : { id, title } ou null
  bookPages: { type: Number, default: 0 },
  story: {
    type: Object,
    default: null,
  },
  // Moments de frise liés à l'album : [{ id, title, date, person: { id, name } }]
  moments: { type: Array, default: () => [] },
});
// Nom et description de l'album traduits à l'avance (bouton si la traduction existe).
const albumTr = useContentTranslation(() => `album:${props.album.id}`, { source: () => [props.album.name, props.album.description], texts: () => [props.album.name, props.album.description] });


const hasMedia = computed(() => (props.album.media?.length ?? 0) > 0);
const storyHref = computed(() => (props.story ? `/stories/${props.story.id}` : `/stories/create?album=${props.album.id}`));

const toast = useToast();
const { confirm } = useConfirm();

const showSharePanel = ref(false);

// ---- Héro carte : fond Leaflet statique centré sur l'album --------------
// Leaflet (JS + CSS) n'est chargé que pour un album géolocalisé.
const heroMapEl = ref(null);
const heroVideoPlays = !window.matchMedia?.('(prefers-reduced-motion: reduce)').matches
  && !navigator.connection?.saveData;
let heroMap = null;
let unmounted = false;

onMounted(async () => {
  if (!props.album.hero_location || !heroMapEl.value) return;
  let L;
  try {
    [L] = await Promise.all([
      import('leaflet').then((m) => m.default),
      import('leaflet/dist/leaflet.css'),
    ]);
  } catch (e) {
    // Fond décoratif : sans la carte, le héros reste lisible (voile + titre).
    console.error('Chargement de la carte impossible :', e);
    return;
  }
  // La page a pu être quittée pendant le chargement.
  if (unmounted || !heroMapEl.value) return;
  const { latitude, longitude, count } = props.album.hero_location;

  // Carte décorative : toutes les interactions sont coupées (le fond ne doit
  // pas voler le scroll de la page).
  heroMap = L.map(heroMapEl.value, {
    zoomControl: false,
    dragging: false,
    scrollWheelZoom: false,
    doubleClickZoom: false,
    boxZoom: false,
    keyboard: false,
    touchZoom: false,
  }).setView([latitude, longitude], 11);

  L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
    maxZoom: 19,
    attribution: '© OpenStreetMap',
  }).addTo(heroMap);

  // Album à plusieurs étapes : carte-trajet. Toutes les étapes numérotées,
  // reliées en pointillé dans l'ordre ; un clic montre les médias d'une étape.
  if (travels.value) {
    const pts = places.value.map((p) => [p.latitude, p.longitude]);
    L.polyline(pts, { color: '#a9521f', weight: 3, opacity: 0.9, dashArray: '6 8', interactive: false }).addTo(heroMap);
    for (const place of places.value) {
      L.marker([place.latitude, place.longitude], {
        icon: L.divIcon({
          className: 'journey-stop',
          html: `<div style="display:flex;align-items:center;justify-content:center;width:30px;height:30px;border-radius:15px;background:#f4c93c;color:#17181a;font-weight:700;font-size:14px;border:3px solid #fff;box-shadow:0 2px 6px rgba(0,0,0,0.35);cursor:pointer;">${place.index}</div>`,
          iconSize: [30, 30],
          iconAnchor: [15, 15],
        }),
        title: `${place.index}. ${place.label}`,
        keyboard: true,
      })
        .bindTooltip(`${place.index}. ${escapeHtml(place.label)}`, { direction: 'top', offset: [0, -14] })
        .on('click', () => showPlace(place))
        .addTo(heroMap);
    }
    // Marges : le titre occupe le bas, les boutons le haut à droite.
    heroMap.fitBounds(L.latLngBounds(pts), { paddingTopLeft: [40, 70], paddingBottomRight: [40, 130], maxZoom: 12 });
    return;
  }

  // Marqueur-vignette, même langage visuel que la page Carte.
  const badge = count > 1
    ? `<div style="position:absolute;top:-6px;right:-6px;min-width:18px;height:18px;padding:0 4px;border-radius:9px;background:#f4c93c;color:#17181a;font-size:11px;font-weight:600;line-height:18px;text-align:center;box-shadow:0 1px 3px rgba(0,0,0,0.3);">${count}</div>`
    : '';
  const thumb = props.album.cover_url
    ? `<img src="${escapeHtml(props.album.cover_url)}" style="width:100%;height:100%;object-fit:cover;" onerror="this.style.display='none'" />`
    : '';
  L.marker([latitude, longitude], {
    icon: L.divIcon({
      className: 'custom-thumb-marker',
      html: `<div style="position:relative;width:56px;height:56px;border-radius:10px;overflow:visible;border:3px solid #fff;box-shadow:0 2px 8px rgba(0,0,0,0.3);background:#e7e5e4;"><div style="width:100%;height:100%;border-radius:7px;overflow:hidden;">${thumb}</div>${badge}</div>
        <div style="width:0;height:0;border-left:8px solid transparent;border-right:8px solid transparent;border-top:8px solid #fff;margin:0 auto;filter:drop-shadow(0 2px 2px rgba(0,0,0,0.2));"></div>`,
      iconSize: [56, 64],
      iconAnchor: [28, 64],
    }),
    interactive: false,
  }).addTo(heroMap);
});

onBeforeUnmount(() => {
  unmounted = true;
  heroMap?.remove();
  heroMap = null;
  document.removeEventListener('click', closeMenuOnOutsideClick);
});

const showParticipants = ref(false);

// ---- Menu ⋯ flottant ------------------------------------------------------
const showActionsMenu = ref(false);
const actionsMenuRef = ref(null);

const closeMenuOnOutsideClick = (event) => {
  if (showActionsMenu.value && actionsMenuRef.value && !actionsMenuRef.value.contains(event.target)) {
    showActionsMenu.value = false;
  }
};
onMounted(() => document.addEventListener('click', closeMenuOnOutsideClick));

const openFromMenu = (action) => {
  showActionsMenu.value = false;
  action();
};

// ---- Mosaïque --------------------------------------------------------------
// Motif déterministe (cycle de 10) : quelques tuiles 2x2 et panoramiques
// cassent la grille uniforme ; grid-flow-dense rebouche les trous.
const mosaicSpan = (index) => {
  const i = index % 10;
  if (i === 0) return 'col-span-2 row-span-2';
  if (i === 4) return 'col-span-2';
  if (i === 7) return 'col-span-2';
  return '';
};

// Diaporama
const slideshowEl = ref(null);
const hasPlayableMedia = computed(() =>
  (props.album.media || []).some((m) => m.type === 'photo' || m.type === 'video')
);
// Au-delà d'une soixantaine d'éléments (cinq minutes), on propose un choix.
const ASK_FROM = 60;
const askSlideshow = ref(false);
const bestOnly = ref(false);
const bestIds = ref([]);
const playable = computed(() => (props.album.media || []).filter((m) => m.type === 'photo' || m.type === 'video'));
const allMinutes = computed(() => Math.max(1, Math.round(playable.value.reduce((s, m) => s + (m.type === 'video' ? Number(m.duration) || 20 : 5), 0) / 60)));
const pinnedCount = computed(() => playable.value.filter((m) => m.type === 'photo' && isPinned(m)).length);
const bestMinutes = computed(() => Math.round((Math.max(BEST_COUNT, pinnedCount.value) * 5) / 60));
const startSlideshow = () => {
  const photos = playable.value.filter((m) => m.type === 'photo').length;
  if (photos > ASK_FROM) askSlideshow.value = true;
  else playSlideshow(false);
};
const playSlideshow = async (best) => {
  askSlideshow.value = false;
  bestOnly.value = best;
  bestIds.value = best ? bestPhotos([...playable.value].sort((a, b) => chronoKey(a).localeCompare(chronoKey(b)))).map((m) => m.id) : [];
  await nextTick();
  slideshowEl.value?.open(0);
};
const showEditModal = ref(false);
const showAddMediaModal = ref(false);
const showGeolocateModal = ref(false);
const showHelp = ref(false);

const geolocating = ref(false);
const geolocateError = ref(null);

const applyAlbumGeolocation = async ({ latitude, longitude }) => {
  geolocating.value = true;
  geolocateError.value = null;
  try {
    const { data } = await axios.post(`/albums/${props.album.id}/geolocate`, { latitude, longitude });
    showGeolocateModal.value = false;
    if (data?.message) toast.success(data.message);
    router.reload();
  } catch (e) {
    geolocateError.value = e.response?.data?.message || t('Erreur lors de la géolocalisation.');
  } finally {
    geolocating.value = false;
  }
};
// Mode sélection : les cases à cocher n'apparaissent qu'une fois activé
// via le menu ⋯ (demande UX : pas de cases par défaut).
const selectionMode = ref(false);
const selectedMediaIds = ref([]);

// « Créer un moment » avec la sélection, titre et position de l'album en suggestion.
const showMakeMoment = ref(false);
const selectedPhotosForMoment = computed(() => {
  const ids = new Set(selectedMediaIds.value);
  return (props.album.media || [])
    .filter((m) => ids.has(m.id) && m.type === 'photo')
    .map((m) => ({ id: m.id, thumbnail_url: smallThumbUrl(m), taken_at: m.taken_at }));
});

const toggleSelectionMode = () => {
  selectionMode.value = !selectionMode.value;
  if (!selectionMode.value) {
    selectedMediaIds.value = [];
    lastSelectedIndex.value = null;
  }
};

const albumMediaIds = computed(() => {
  return props.album.media?.map((m) => m.id) || [];
});

// Étape choisie sur la carte-trajet (null : tout l'album).
const placeFilter = ref(null);
// Album à thème : « Tout voir » d'un bloc (les mariés, une décennie…).
const idsFilter = ref(null);
const roleEdit = ref(null);
const showHighlights = computed(() => !!props.album.highlights?.sections?.length
  && !idsFilter.value && !placeFilter.value && !unidentifiedOnly.value);
const filterTo = (f) => {
  idsFilter.value = f;
  requestAnimationFrame(() => document.getElementById('album-grid')?.scrollIntoView({ behavior: 'smooth', block: 'start' }));
};
const editRole = (section) => {
  roleEdit.value = { role: section.role, title: section.title, people: section.people || [] };
};
const openFromHighlights = (media) => {
  const index = albumMedia.value.findIndex((m) => m.id === media.id);
  if (index >= 0) handleMediaClick(media, index);
};
// « Qui est-ce ? » (téléphone) : seules les photos avec des visages à nommer.
const unidentifiedOnly = ref(false);
const pendingFacesCount = computed(() =>
  (props.album.media || []).reduce((n, m) => n + (m.pending_faces_count || 0), 0)
);
const participantsPreview = computed(() => props.album.participants_preview || []);

// « Rattacher à un moment » : qui peut compléter la frise (pas un invité ni
// une tablette). L'album entier, ou la sélection ; personnes proposées : les
// participants de l'album et celles de ses moments déjà liés.
const canEditTimeline = computed(() => {
  const u = usePage().props.auth?.user;
  return !!u && !u.is_guest && !u.simple_mode;
});
const momentTarget = ref(null);
// Sélection rangée dans un moment : photos et documents (pas les vidéos).
const selectedForMoment = computed(() => {
  const ids = new Set(selectedMediaIds.value);
  return (props.album.media || []).filter((m) => ids.has(m.id) && (m.type === 'photo' || m.type === 'document')).map((m) => m.id);
});
const momentSuggestions = computed(() => {
  const list = [...props.moments.map((m) => m.person), ...participantsPreview.value];
  return list.filter((p, i) => list.findIndex((o) => o.id === p.id) === i);
});
const filteredMedia = computed(() => {
  let all = props.album.media || [];
  if (unidentifiedOnly.value) all = all.filter((m) => (m.pending_faces_count || 0) > 0);
  if (idsFilter.value) {
    const keep = new Set(idsFilter.value.ids);
    all = all.filter((m) => keep.has(m.id));
  }
  if (!placeFilter.value) return all;
  const ids = new Set(placeFilter.value.media_ids);
  return all.filter((m) => ids.has(m.id));
});
// Album de plusieurs époques : par année (pas un voyage ni une cérémonie).
const groups = computed(() => (['voyage', 'mariage', 'bapteme'].includes(props.album.theme) ? null : yearGroups(filteredMedia.value)));
const albumMedia = computed(() => (groups.value ? groups.value.flatMap((g) => g.media) : filteredMedia.value));
// Gros album : la galerie arrive par paquets (le mariage : 465 tuiles). Le
// nombre affiché est retenu, pour revenir au même endroit après une photo.
const PAGE = 60;
const shown = useRemember(ref(PAGE), `album-shown-${props.album.id}`);
const shownMedia = computed(() => albumMedia.value.slice(0, shown.value));
// Ce qui est affiché, par groupe ; `index` reste la place dans tout l'album
// (visionneuse, sélection), `place` celle dans le groupe (mosaïque).
const shownGroups = computed(() => {
  let index = 0;
  return (groups.value || [{ key: 'all', title: null, media: albumMedia.value }])
    .map((g) => ({ key: g.key, title: g.title, total: g.media.length, items: g.media.map((media, place) => ({ media, place, index: index++ })).filter((i) => i.index < shown.value) }))
    .filter((g) => g.items.length);
});
// Petites époques voisines : côte à côte (largeur = nombre de photos).
const SMALL = {
  1: { span: '', cols: 'grid-cols-1' },
  2: { span: 'col-span-2', cols: 'grid-cols-2' },
  3: { span: 'col-span-2 sm:col-span-3', cols: 'grid-cols-2 sm:grid-cols-3' },
};
const shownRows = computed(() => {
  const rows = [];
  let small = false;
  for (const g of shownGroups.value) {
    const isSmall = g.title !== null && g.total <= 3;
    if (isSmall && small) rows[rows.length - 1].push(g);
    else rows.push([g]);
    small = isSmall;
  }
  return rows;
});
const showMore = () => { shown.value += PAGE; };
const moreEl = ref(null);
let moreObserver = null;
watch([moreEl, shown], ([el]) => {
  moreObserver?.disconnect();
  if (!el || !('IntersectionObserver' in window)) return;
  // Recréé à chaque paquet : si le bas est encore à l'écran, on continue.
  moreObserver = new IntersectionObserver(([e]) => e.isIntersecting && showMore(), { rootMargin: '1200px 0px' });
  moreObserver.observe(el);
}, { flush: 'post' });
onBeforeUnmount(() => moreObserver?.disconnect());

// Période et qui voit l'album : dites ici, plus dans la liste des albums.
const audience = computed(() => albumAudience(props.album));
const period = computed(() => {
  const dates = (props.album.media || []).map((m) => m.taken_at).filter(Boolean).sort();
  return albumPeriod(dates[0], dates[dates.length - 1]);
});

// « 450 photos · 15 vidéos »
const contentText = computed(() => {
  const n = (type) => (props.album.media || []).filter((m) => m.type === type).length;
  const [photos, videos, docs] = [n('photo'), n('video'), n('document')];
  return [
    photos || !(videos + docs) ? tc(':count photo|:count photos', photos) : null,
    videos ? tc(':count vidéo|:count vidéos', videos) : null,
    docs ? tc(':count document|:count documents', docs) : null,
  ].filter(Boolean).join(' · ');
});

// Album tourné à plusieurs endroits : carte-trajet et diaporama qui voyage.
const places = computed(() => props.album.places || []);
const travels = computed(() => places.value.length > 1);
const placeOfMedia = computed(() => {
  const map = new Map();
  for (const p of places.value) for (const id of p.media_ids) map.set(id, p);
  return map;
});
const showPlace = (place) => {
  placeFilter.value = place;
  requestAnimationFrame(() => document.getElementById('album-grid')?.scrollIntoView({ behavior: 'smooth', block: 'start' }));
};

// Propriétaire de l'album (les actions de gestion — couverture, modif,
// partage — lui sont réservées ; le backend le vérifie aussi).
const isOwner = computed(() => props.album.is_owner !== false);
const currentUserId = computed(() => usePage().props.auth?.user?.id ?? null);
// Album ouvert aux contributions : ajouter ses photos, situer celles qui
// n'ont pas encore de lieu (le propriétaire situe tout l'album).
const canContribute = computed(() => isOwner.value || !!props.album.can_contribute);
const canGeolocate = computed(() => isOwner.value || (canContribute.value && (props.album.unlocated_count || 0) > 0));

// Médias de la sélection que l'utilisateur a le droit de RETIRER : tout s'il
// est propriétaire de l'album, sinon uniquement ceux qu'il y a lui-même
// ajoutés (ou ses propres photos).
const removableSelectedIds = computed(() => {
  if (isOwner.value) {
    return selectedMediaIds.value;
  }
  return selectedMediaIds.value.filter((id) => {
    const media = mediaById.value.get(id);
    return media && (media.pivot?.added_by === currentUserId.value || media.user_id === currentUserId.value);
  });
});

const isSelected = (id) => selectedMediaIds.value.includes(id);

// Ancre de la dernière sélection, pour la sélection de plage au shift+clic
// (même comportement que la galerie).
const lastSelectedIndex = ref(null);

// Applique la sélection : shift+clic depuis une ancre = ajoute toute la
// plage (dans l'ordre affiché) ; sinon bascule l'élément.
const applySelection = (media, index, event) => {
  if (event?.shiftKey && lastSelectedIndex.value !== null) {
    const [start, end] = lastSelectedIndex.value < index
      ? [lastSelectedIndex.value, index]
      : [index, lastSelectedIndex.value];
    const rangeIds = albumMedia.value.slice(start, end + 1).map((m) => m.id);
    selectedMediaIds.value = Array.from(new Set([...selectedMediaIds.value, ...rangeIds]));
  } else {
    const position = selectedMediaIds.value.indexOf(media.id);
    if (position === -1) {
      selectedMediaIds.value.push(media.id);
    } else {
      selectedMediaIds.value.splice(position, 1);
    }
  }
  lastSelectedIndex.value = index;
};

const editSelected = () => {
  if (selectedMediaIds.value.length === 1) {
    router.visit(`/media/${selectedMediaIds.value[0]}?album=${props.album.id}`);
  }
};

// Fond du titre : clair (carte, dégradé) → titre noir ; image ou vidéo → blanc.
const heroLight = computed(() => !props.album.hero && (Boolean(props.album.hero_location) || !props.album.cover_url));
const selectedHeroCandidate = computed(() => {
  if (selectedMediaIds.value.length !== 1) return null;
  const media = mediaById.value.get(selectedMediaIds.value[0]);
  return media && ['photo', 'video'].includes(media.type) ? media : null;
});
const heroVideoChoice = ref(null);
const heroVideoStart = ref(0);
const chooseHero = (media) => {
  if (media.type === 'video') {
    heroVideoStart.value = 0;
    heroVideoChoice.value = media;
  } else {
    setHero(media);
  }
};
const setHero = async (media, start = 0) => {
  try {
    const { data } = await axios.post(`/albums/${props.album.id}/hero`, { media_id: media?.id ?? null, start });
    heroVideoChoice.value = null;
    selectedMediaIds.value = [];
    toast.success(data.message);
    router.reload({ only: ['album'] });
  } catch (error) {
    toast.error(error.response?.data?.message || t('Impossible de changer le fond du titre.'));
  }
};

// « À la une » : en tête de l'album, dans l'ordre de sélection.
const isPinned = (media) => media.pivot?.pin_order !== null && media.pivot?.pin_order !== undefined;
const mediaById = computed(() => new Map((props.album.media || []).map((m) => [m.id, m])));
const selectedToPin = computed(() => selectedMediaIds.value.filter((id) => !isPinned(mediaById.value.get(id) || {})));
const selectedPinned = computed(() => selectedMediaIds.value.filter((id) => isPinned(mediaById.value.get(id) || {})));
const pinSelected = async (pinned) => {
  try {
    await axios.post(`/albums/${props.album.id}/pin`, {
      media_ids: pinned ? selectedToPin.value : selectedPinned.value,
      pinned,
    });
    selectedMediaIds.value = [];
    router.reload({ only: ['album'] });
  } catch (error) {
    toast.error(error.response?.data?.message || t('Impossible de modifier la une.'));
  }
};

const setAsCover = async () => {
  if (selectedMediaIds.value.length !== 1) return;
  try {
    await axios.post(`/albums/${props.album.id}/cover`, { media_id: selectedMediaIds.value[0] });
    selectedMediaIds.value = [];
    router.reload();
  } catch (error) {
    toast.error(error.response?.data?.message || t('Erreur lors de la définition de la couverture.'));
  }
};

// En mode sélection, le clic sur la tuile coche/décoche (comme la galerie) ;
// sinon il ouvre la visionneuse (photos et vidéos) ou la fiche (documents).
const handleMediaClick = (media, index, event) => {
  if (selectionMode.value) {
    applySelection(media, index, event);
    return;
  }
  if (!openLightbox(media)) {
    // Document : sa fiche (liseuse), qui feuillette l'album (précédent / suivant).
    router.visit(`/media/${media.id}?album=${props.album.id}`);
  }
};

const handleAlbumUpdated = () => {
  router.reload();
};

const handleMediaAdded = () => {
  router.reload();
};

const removeSelectedMedia = async () => {
  const ids = removableSelectedIds.value;
  if (ids.length === 0) return;

  const ok = await confirm({
    title: t("Retirer de l'album"),
    message: (props.album.is_smart
      // Album intelligent : la photo retirée ne revient pas avec le recalcul.
      ? tc("Retirer :count média de l'album ? Il ne sera pas supprimé et ne reviendra pas automatiquement.|Retirer :count médias de l'album ? Ils ne seront pas supprimés et ne reviendront pas automatiquement.", ids.length)
      : tc("Retirer :count média de l'album ? Les médias ne seront pas supprimés.|Retirer :count médias de l'album ? Les médias ne seront pas supprimés.", ids.length))
      // Contributeur : les éléments ajoutés par d'autres restent.
      + (ids.length < selectedMediaIds.value.length ? ` ${t('Seuls les éléments que vous avez ajoutés sont retirés.')}` : ''),
    confirmLabel: t('Retirer'),
    danger: true,
  });
  if (!ok) return;

  try {
    await axios.delete(`/albums/${props.album.id}/media`, {
      data: { media_ids: ids },
    });
    selectedMediaIds.value = [];
    router.reload();
  } catch (error) {
    toast.error(error.response?.data?.message || t("Impossible de retirer ces médias de l'album."));
  }
};

const deleteAlbum = async () => {
  const ok = await confirm({
    title: t('Supprimer cet album'),
    message: t('Êtes-vous sûr de vouloir supprimer cet album ? Les médias ne seront pas supprimés.'),
    confirmLabel: t('Supprimer'),
    danger: true,
  });
  if (!ok) return;

  try {
    await axios.delete(`/albums/${props.album.id}`);
    router.visit('/albums');
  } catch (error) {
    toast.error(error.response?.data?.message || t("Impossible de supprimer l'album."));
  }
};

// Visionneuse partagée (reconstruite quand la liste de médias change)
const { open: openLightbox } = usePhotoSwipe(() => albumMedia.value, {
  watchSource: () => props.album.media,
  detailLink: true,
  detailQuery: () => ({ album: props.album.id }),
});

// Slides du diaporama : médias jouables normalisés (poids fort aux visages).
// Album à plusieurs étapes : tout l'album, dans l'ordre chronologique, chaque
// média portant son lieu (le diaporama vole d'une étape à la suivante).
const chronoKey = (m) => [m.taken_at || '9999', String(m.clip_start ?? 0).padStart(8, '0'), m.created_at || ''].join('|');
const slideshowSlides = computed(() => {
  const list = bestOnly.value
    ? bestIds.value.map((id) => mediaById.value.get(id)).filter(Boolean)
    : (travels.value ? [...playable.value].sort((a, b) => chronoKey(a).localeCompare(chronoKey(b))) : playable.value);
  return list.map((m) => {
    const place = placeOfMedia.value.get(m.id);
    return {
      key: m.id,
      type: m.type,
      src: slideUrl(m),
      label: m.title || m.original_name,
      when: m.taken_at ? formatMediaDate(m) : null,
      weight: m.matched_faces_count > 0 ? 3 : 1,
      place: place ? { index: place.index, label: place.label, latitude: place.latitude, longitude: place.longitude } : null,
    };
  });
});
</script>

<style scoped>
@reference "../../../css/app.css";
.album-chip {
  @apply shrink-0 h-11 px-3.5 rounded-full border border-surface-200 bg-white text-surface-900 text-sm font-semibold inline-flex items-center gap-1.5 whitespace-nowrap;
}
</style>
