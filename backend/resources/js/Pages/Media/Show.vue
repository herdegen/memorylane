<template>
  <Head :title="media.title || media.original_name" />
  <AppLayout>
    <div class="py-3 sm:py-12" @touchstart.passive="onTouchStart" @touchend.passive="onTouchEnd">
      <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
        <!-- Retour : vers la page d'où l'on vient (fiche personne, album,
             galerie…), repli « Mes photos » en accès direct. Ouvert depuis un
             album : précédent / suivant dans l'album, sans le quitter. -->
        <div class="mb-3 sm:mb-6 flex items-center gap-3">
          <a
            :href="back.href"
            class="max-sm:min-h-10 inline-flex items-center text-sm text-surface-600 hover:text-surface-900 transition min-w-0"
            @click.prevent="goBack"
          >
            <svg class="w-4 h-4 mr-2 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7" />
            </svg>
            <span class="truncate">{{ back.label }}</span>
          </a>
          <nav
            v-if="albumNav"
            class="ml-auto flex items-center gap-1.5 sm:gap-2 shrink-0"
            :aria-label="$t('Dans l’album :name', { name: albumNav.album.name })"
          >
            <span class="hidden md:inline max-w-[16rem] truncate text-sm text-surface-500">📁 {{ albumNav.album.name }}</span>
            <component
              :is="albumNav.prev ? Link : 'span'"
              :href="albumNav.prev ? albumNavHref(albumNav.prev) : undefined"
              :replace="albumNav.prev ? true : undefined"
              class="inline-flex items-center justify-center w-10 h-10 rounded-full border border-surface-300 bg-white text-surface-700 transition"
              :class="albumNav.prev ? 'hover:bg-surface-50 hover:text-brand-700 dark:hover:text-brand-300' : 'opacity-40'"
              :title="$t('Précédent dans l’album')"
              :aria-label="$t('Précédent dans l’album')"
              :aria-disabled="albumNav.prev ? undefined : 'true'"
            >
              <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7" /></svg>
            </component>
            <span class="min-w-[3.5rem] text-center text-sm font-semibold tabular-nums text-surface-700" aria-live="polite">{{ albumNav.position }} / {{ albumNav.total }}</span>
            <component
              :is="albumNav.next ? Link : 'span'"
              :href="albumNav.next ? albumNavHref(albumNav.next) : undefined"
              :replace="albumNav.next ? true : undefined"
              class="inline-flex items-center justify-center w-10 h-10 rounded-full border border-surface-300 bg-white text-surface-700 transition"
              :class="albumNav.next ? 'hover:bg-surface-50 hover:text-brand-700 dark:hover:text-brand-300' : 'opacity-40'"
              :title="$t('Suivant dans l’album')"
              :aria-label="$t('Suivant dans l’album')"
              :aria-disabled="albumNav.next ? undefined : 'true'"
            >
              <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7" /></svg>
            </component>
          </nav>
        </div>

        <!-- Ajouté à MA fiche par quelqu'un : à valider -->
        <div
          v-if="ficheAsked"
          class="mb-6 flex flex-wrap items-center gap-3 rounded-xl border border-brand-200 bg-brand-50 px-4 py-3 dark:border-brand-500/30 dark:bg-brand-500/10"
        >
          <p class="flex-1 min-w-0 text-sm text-surface-800">
            {{ $t(':name a ajouté ce média à ta fiche. L’afficher pour tout le monde ?', { name: ficheRequest.by || $t('Quelqu’un') }) }}
          </p>
          <button type="button" class="rounded-md bg-action px-3 py-1.5 text-sm font-semibold text-white hover:bg-action-hover" @click="decideFiche(true)">
            {{ $t('Afficher pour tout le monde') }}
          </button>
          <button type="button" class="rounded-md px-3 py-1.5 text-sm font-semibold text-surface-700 hover:bg-surface-100" @click="decideFiche(false)">
            {{ $t('Garder privé') }}
          </button>
        </div>

        <!-- Document (lettre, acte, journal, PDF) : la liseuse, page et texte
             côte à côte ; le reste de la fiche passe dessous. -->
        <template v-if="reader">
          <DocumentReader
            :media="media"
            :reader="reader"
            :can-edit="canEditFaces"
            :viewer-pages="docPages"
            @details="scrollToDetails"
          />
          <h2 id="doc-details" class="mt-8 mb-4 font-display text-2xl font-semibold text-surface-900 scroll-mt-20">{{ $t('À propos de ce document') }}</h2>
          <div v-if="stories.length" class="mb-6 rounded-xl border border-surface-200 bg-white p-4">
            <p class="text-sm font-semibold text-surface-900 mb-2">{{ $t('Cité dans les histoires') }}</p>
            <ul class="space-y-1">
              <li v-for="s in stories" :key="s.id">
                <Link :href="`/stories/${s.id}`" class="text-sm font-semibold text-brand-700 hover:underline dark:text-brand-300">📖 {{ s.title }}</Link>
              </li>
            </ul>
          </div>
        </template>

        <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
          <!-- Quand, où, dans quel album : la première chose qu'on cherche. -->
          <div v-if="!reader" class="order-2 lg:order-none lg:col-span-3 -mt-2 lg:mt-0 lg:-mb-2">
            <h1 v-if="media.title" class="font-display text-2xl sm:text-3xl font-bold text-surface-900 text-balance mb-1">{{ media.title }}</h1>
            <h1 v-else class="sr-only">{{ media.original_name }}</h1>
            <p v-if="media.description" class="mb-2 text-[15px] text-surface-700 whitespace-pre-line">{{ media.description }}</p>
            <div class="flex flex-wrap items-center gap-2">
              <component :is="canEditFaces ? 'button' : 'span'" :type="canEditFaces ? 'button' : undefined" class="ml-fact" :class="{ 'is-missing': !whenText }" :title="canEditFaces ? $t('Corriger la date') : undefined" @click="canEditFaces && editInfo()">
                <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2" /><path stroke-linecap="round" d="M3 10h18M8 3v4M16 3v4" /></svg>
                <span v-if="whenText" class="font-hand text-[23px] leading-none pt-1">{{ whenText }}</span>
                <template v-else>{{ (canEditFaces ? $t('Dater cette photo') : $t('Date inconnue')) }}</template>
              </component>
              <component :is="where || canEditFaces ? 'button' : 'span'" v-if="where || canEditFaces" type="button" class="ml-fact" :class="{ 'is-missing': !where }" @click="where ? router.visit(whereHref) : geo?.edit()">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 21s7-6.3 7-11.5a7 7 0 10-14 0C5 14.7 12 21 12 21z" /><circle cx="12" cy="9.5" r="2.5" /></svg>
                {{ where || $t('Placer sur la carte') }}
              </component>
              <Link v-for="a in albums.slice(0, 2)" :key="a.id" :href="`/albums/${a.id}`" class="ml-fact">
                <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="6" width="18" height="14" rx="2" /><path stroke-linecap="round" d="M7 3h10" /></svg>
                <span class="truncate">{{ a.name }}</span>
              </Link>
            </div>
          </div>

          <!-- Media preview (left side - 2 columns) -->
          <div v-if="!reader" class="order-1 lg:order-none lg:col-span-2 min-w-0">
            <div class="bg-white rounded-lg shadow-xs overflow-hidden">
              <!-- Image with face detection overlay -->
              <div v-if="media.type === 'photo'" class="relative bg-black" data-tour="faces">
                <!-- Photo retouchée : on bascule vers le scan d'origine et retour. -->
                <span
                  v-if="media.retouched"
                  class="absolute left-2 top-2 z-10 px-2 py-1 rounded-md bg-black/60 text-snow text-xs font-semibold pointer-events-none"
                >{{ showScan ? $t('Scan d’origine') : $t('Retouchée') }}</span>
                <FaceDetectionOverlay
                  :image-url="shownPhotoUrl"
                  :alt="media.original_name"
                  :faces="media.detected_faces || []"
                  :draw-mode="addingFace"
                  @face-click="handleFaceClick"
                  @region-drawn="handleRegionDrawn"
                />
              </div>

              <!-- Visage touché : le fil jusqu'à cette personne -->
              <div v-if="media.type === 'photo' && faceLine" id="face-line" class="scroll-mb-24 relative px-4 pt-3 pb-1 border-t border-surface-200">
                <p class="pr-10 text-sm text-surface-600">
                  <Link :href="`/people/${faceLine.person.id}`" class="font-semibold text-surface-900 hover:underline">{{ faceLine.person.name }}</Link>
                  <template v-if="faceLine.relation"> · {{ faceLine.relation }}</template>
                </p>
                <button type="button" class="absolute top-1 right-1 w-10 h-10 inline-flex items-center justify-center text-surface-500 hover:text-surface-900" :aria-label="$t('Fermer')" @click="faceLine = null">
                  <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" d="M6 6l12 12M18 6L6 18" /></svg>
                </button>
                <KinshipLine :line="faceLine.line" class="mt-1" />
              </div>

              <!-- Sous la photo : original en grand (tous), ajout manuel d'un
                   visage (admin et propriétaire). Toujours affichée pour une
                   photo : la chaîne v-else-if vidéo/document en dépend. -->
              <div v-if="media.type === 'photo'" class="flex flex-wrap items-center gap-x-4 gap-y-1 px-4 py-1 border-t border-surface-100">
                <button
                  type="button"
                  class="min-h-11 text-sm font-semibold text-brand-700 dark:text-brand-300 hover:underline"
                  @click="viewingOriginal = true"
                >
                  {{ $t('Voir l’original') }}
                  <span v-if="media.width && media.height" class="font-normal text-surface-500">({{ media.width }} × {{ media.height }})</span>
                </button>
                <button
                  v-if="media.retouched"
                  type="button"
                  class="min-h-11 text-sm font-semibold text-brand-700 dark:text-brand-300 hover:underline"
                  :aria-pressed="showScan"
                  @click="showScan = !showScan"
                >
                  {{ showScan ? $t('✨ Voir la version retouchée') : $t('🎞️ Voir le scan d’origine') }}
                </button>
                <template v-if="canEditFaces">
                  <button
                    type="button"
                    :disabled="savingFace"
                    class="min-h-11 text-sm font-semibold text-brand-700 dark:text-brand-300 hover:underline disabled:opacity-50"
                    @click="addingFace = !addingFace"
                  >
                    {{ addingFace ? $t('Annuler') : $t('＋ Ajouter un visage') }}
                  </button>
                  <span v-if="addingFace && !savingFace" class="text-xs text-surface-500">
                    {{ $t('Cliquez-glissez sur la photo pour entourer le visage.') }}
                  </span>
                  <span v-if="savingFace" class="text-xs text-brand-600">{{ $t('Ajout du visage…') }}</span>
                </template>
              </div>

              <!-- Video -->
              <div v-else-if="media.type === 'video' && media.converting" class="flex flex-col items-center justify-center gap-3 p-12 bg-surface-900 text-center text-white aspect-video">
                <svg class="h-10 w-10 animate-spin text-white/80" fill="none" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-opacity="0.3" stroke-width="3" /><path d="M21 12a9 9 0 00-9-9" stroke="currentColor" stroke-width="3" stroke-linecap="round" /></svg>
                <p class="text-lg font-semibold">{{ $t('Vidéo en cours de conversion') }}</p>
                <p class="max-w-md text-sm text-white/70">{{ $t('Elle sera lisible dans quelques minutes (un long film peut prendre un quart d’heure). Cette page se mettra à jour toute seule.') }}</p>
              </div>
              <div v-else-if="media.type === 'video'">
                <VideoPlayer
                  ref="playerRef"
                  :src="videoUrl"
                  :poster="thumbnailUrl"
                />
              </div>

              <!-- Document PDF lu en pages (chronique, acte, lettre…) : on le feuillette -->
              <div v-else-if="pdfPages.length" class="bg-surface-100">
                <div class="flex flex-wrap items-center justify-between gap-2 px-4 py-2.5 bg-white border-b border-surface-200 text-sm">
                  <span class="text-surface-600">{{ $tc(':count page|:count pages', pdfPages.length) }} · {{ formatFileSize(media.size) }}</span>
                  <a :href="`/media/${media.id}/download`" class="font-semibold text-brand-700 hover:underline">{{ $t('Télécharger le PDF') }}</a>
                </div>
                <div class="max-h-[80vh] overflow-y-auto p-3 sm:p-4 flex flex-col items-center gap-3" data-tour="pdf-pages">
                  <a v-for="(pg, i) in pdfPages" :key="pg.conversion_name" :href="pg.url" target="_blank" rel="noopener" class="block w-full max-w-3xl">
                    <img :src="pg.url" :alt="$t('Page :n', { n: i + 1 })" class="w-full rounded shadow-sm bg-white" loading="lazy" decoding="async" />
                    <span class="block mt-1 text-center text-xs text-surface-500">{{ $t('Page :n', { n: i + 1 }) }}</span>
                  </a>
                </div>
              </div>

              <!-- Document -->
              <div v-else class="flex flex-col items-center justify-center p-12 bg-surface-50">
                <svg class="h-24 w-24 text-surface-400 mb-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                  <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 21h10a2 2 0 002-2V9.414a1 1 0 00-.293-.707l-5.414-5.414A1 1 0 0012.586 3H7a2 2 0 00-2 2v14a2 2 0 002 2z" />
                </svg>
                <h3 class="text-lg font-medium text-surface-900 mb-2">{{ media.original_name }}</h3>
                <p class="text-sm text-surface-500 mb-4">{{ $t('Document (:size)', { size: formatFileSize(media.size) }) }}</p>
                <a
                  :href="`/media/${media.id}/download`"
                  class="inline-flex items-center px-4 py-2 bg-action text-white rounded-lg hover:bg-action-hover transition"
                >
                  <svg class="w-4 h-4 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4" />
                  </svg>
                  {{ $t('Télécharger') }}
                </a>
              </div>
            </div>

            <!-- Détection de visages sur l'image extraite (vidéos) -->
            <div v-if="media.type === 'video'" class="mt-4 bg-white rounded-lg shadow-xs overflow-hidden">
              <div class="px-4 py-3 border-b border-surface-100 flex items-center justify-between">
                <h2 class="text-sm font-semibold text-surface-900">{{ $t("Visages sur l'image du clip") }}</h2>
                <div v-if="canEditFaces" class="flex flex-wrap items-center justify-end gap-x-4 gap-y-1">
                  <button
                    type="button"
                    :disabled="settingFrame"
                    class="text-sm font-medium text-brand-600 hover:text-brand-800 disabled:opacity-50"
                    :title="$t('L\'image affichée en ce moment dans le lecteur devient la miniature ; les visages y sont recherchés à nouveau')"
                    @click="useCurrentFrame"
                  >
                    {{ settingFrame ? $t('Préparation…') : $t('🖼 Utiliser l’image actuelle') }}
                  </button>
                  <button
                    type="button"
                    :disabled="savingFace"
                    class="text-sm font-medium text-brand-600 hover:text-brand-800 disabled:opacity-50"
                    @click="addingFace = !addingFace"
                  >
                    {{ addingFace ? $t('Annuler') : $t('＋ Ajouter un visage') }}
                  </button>
                </div>
              </div>
              <div class="relative bg-black">
                <FaceDetectionOverlay
                  :image-url="faceImageUrl"
                  :alt="media.original_name"
                  :faces="media.detected_faces || []"
                  :draw-mode="addingFace"
                  @face-click="handleFaceClick"
                  @region-drawn="handleRegionDrawn"
                />
              </div>
              <p v-if="addingFace && !savingFace" class="px-4 py-2 text-xs text-surface-500">
                {{ $t("Cliquez-glissez sur l'image pour entourer le visage.") }}
              </p>
              <p v-if="savingFace" class="px-4 py-2 text-xs text-brand-600">{{ $t('Ajout du visage…') }}</p>
            </div>

            <!-- Provenance : ce média est un clip d'une vidéo source -->
            <div
              v-if="media.source_media"
              class="mt-4 flex items-center gap-3 rounded-lg bg-surface-50 border border-surface-200 px-4 py-3"
            >
              <svg class="w-5 h-5 text-surface-400 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M14.121 14.121L19 19m-7-7l7-7m-7 7l-2.879 2.879M12 12L9.121 9.121m0 5.758a3 3 0 10-4.243 4.243 3 3 0 004.243-4.243zm0-5.758a3 3 0 10-4.243-4.243 3 3 0 004.243 4.243z" />
              </svg>
              <p class="text-sm text-surface-600">
                <Trans text="Extrait de :source">
                  <template #source>
                    <Link :href="`/media/${media.source_media.id}`" class="font-medium text-brand-600 hover:text-brand-800">
                      {{ media.source_media.original_name }}
                    </Link>
                  </template>
                </Trans>
                <span v-if="media.clip_start != null && media.clip_end != null" class="text-surface-400">
                  ({{ formatDuration(media.clip_start) }} → {{ formatDuration(media.clip_end) }})
                </span>
              </p>
            </div>

            <!-- Vidéo découpée : elle n'apparaît plus dans les listes, ses clips la remplacent -->
            <div v-if="media.clips && media.clips.length" class="mt-4 rounded-lg bg-surface-50 border border-surface-200 px-4 py-3">
              <p class="text-sm text-surface-700">
                {{ $tc('Vidéo découpée en :count clip : c’est lui qu’on retrouve dans les albums et sur les fiches.|Vidéo découpée en :count clips : ce sont eux qu’on retrouve dans les albums et sur les fiches.', media.clips.length) }}
              </p>
              <div v-if="clipPeople.length" class="mt-2.5">
                <p class="text-xs font-semibold uppercase tracking-wider text-surface-400 mb-1.5">{{ $t('Dans les clips') }}</p>
                <div class="flex flex-wrap gap-1.5">
                  <Link
                    v-for="p in clipPeople"
                    :key="p.id"
                    :href="`/people/${p.id}`"
                    class="inline-flex items-center gap-1.5 rounded-full bg-white border border-surface-200 py-0.5 pl-0.5 pr-2.5 text-sm text-surface-800 hover:border-brand-400"
                  >
                    <PersonAvatar :person="p" :size="6" />
                    {{ p.name }}
                    <span class="text-xs text-surface-400">{{ p.clips_count }}</span>
                  </Link>
                </div>
              </div>
            </div>

            <!-- Éditeur de découpe : vidéo source (pas un clip) -->
            <div v-if="media.type === 'video' && !media.source_media_id" class="mt-4">
              <VideoClipEditor
                :media-id="media.id"
                :duration="media.duration"
                :get-current-time="playerGetCurrentTime"
                :seek-to="playerSeekTo"
              />
            </div>

            <!-- Clips déjà découpés à partir de cette vidéo -->
            <div v-if="media.clips && media.clips.length" class="mt-4 bg-white rounded-lg shadow-xs p-6">
              <h2 class="text-lg font-semibold text-surface-900 mb-4">{{ $t('Clips (:count)', { count: media.clips.length }) }}</h2>
              <div class="grid grid-cols-2 sm:grid-cols-3 gap-3">
                <Link
                  v-for="clip in media.clips"
                  :key="clip.id"
                  :href="`/media/${clip.id}`"
                  class="group block"
                >
                  <div class="relative aspect-video rounded-lg overflow-hidden bg-black">
                    <img
                      v-if="clipThumb(clip)"
                      :src="clipThumb(clip)"
                      :alt="clip.original_name"
                      class="w-full h-full object-cover group-hover:opacity-90"
                      loading="lazy"
                    />
                    <span
                      v-if="clip.duration"
                      class="absolute bottom-1 right-1 px-1.5 py-0.5 text-[10px] font-medium text-white bg-black/60 rounded"
                    >{{ formatDuration(clip.duration) }}</span>
                  </div>
                  <p class="mt-1 text-xs text-surface-700 truncate">{{ clip.title || clip.original_name }}</p>
                </Link>
              </div>
            </div>
          </div>

          <!-- Media info (right side - 1 column).
               Personnes, moments, souvenirs racontés d'abord, partout
               (`order-*`) ; sur téléphone, le reste (`ml-more`) derrière un bouton. -->
          <div class="order-3 lg:order-none flex flex-col gap-4 sm:gap-6 min-w-0" :class="{ 'ml-more-open': showMore, 'lg:col-span-3 lg:block lg:columns-2 lg:gap-6 lg:*:mb-6 lg:*:break-inside-avoid': reader }">
            <!-- Téléphone : le courant d'abord ; le reste derrière ce bouton. -->
            <button type="button" class="order-4 sm:hidden min-h-12 rounded-xl border border-surface-300 bg-white px-4 flex items-center justify-between text-[15px] font-semibold text-surface-900" :aria-expanded="showMore" @click="showMore = !showMore">
              {{ showMore ? $t('Moins d’options') : $t('Informations, lieu, tags, télécharger…') }}
              <svg class="w-5 h-5 text-surface-500 transition-transform" :class="{ 'rotate-180': showMore }" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M6 9l6 6 6-6" /></svg>
            </button>

            <!-- Basic info with editor -->
            <MediaInfoEditor ref="info" data-tour="info" class="order-6 ml-more" :media="media" :can-edit="canEditFaces" :edit-on-open="editOnOpen" @updated="handleMediaUpdated" />

            <!-- Albums où se trouve ce média -->
            <div class="order-6 bg-white rounded-xl border border-surface-200 shadow-xs p-4 ml-more">
              <p class="text-sm font-semibold text-surface-900 mb-2">{{ $t('Dans les albums') }}</p>
              <ul v-if="albums.length" class="flex flex-wrap gap-2">
                <li v-for="a in albums" :key="a.id">
                  <Link :href="`/albums/${a.id}`" class="inline-flex items-center gap-1 rounded-full bg-surface-100 px-3 py-1 text-sm font-medium text-surface-800 hover:bg-brand-50 hover:text-brand-700 dark:hover:bg-brand-500/15 dark:hover:text-brand-300">📁 {{ a.name }}</Link>
                </li>
              </ul>
              <p v-else class="text-sm text-surface-500">{{ $t('Dans aucun album.') }}</p>
            </div>

            <!-- Partagé avec une branche de l'arbre (propriétaire) -->
            <div v-if="branchList.length" class="order-6 bg-white rounded-xl border border-surface-200 shadow-xs p-4 ml-more">
              <p class="text-sm font-semibold text-surface-900 mb-2">{{ $t('Partagé avec') }}</p>
              <div class="flex flex-wrap gap-2">
                <span
                  v-for="b in branchList"
                  :key="b.id"
                  class="inline-flex items-center gap-1.5 h-8 pl-3 pr-1 rounded-full text-sm font-semibold border border-amber-300 bg-amber-50 text-amber-800 dark:bg-amber-500/10 dark:text-amber-200"
                >
                  {{ $t('Branche de :name', { name: b.person.name }) }}<span v-if="b.include_spouses" class="font-normal">{{ $t(' + conjoints') }}</span>
                  <button type="button" class="w-6 h-6 rounded-full hover:bg-black/10" :aria-label="$t('Ne plus partager avec la branche de :name', { name: b.person.name })" @click="removeBranch(b)">×</button>
                </span>
              </div>
            </div>

            <!-- Mémos vocaux : la famille raconte la photo -->
            <VoiceNotesPanel
              data-tour="voice"
              class="order-3"
              v-if="media.type === 'photo'"
              :media-id="media.id"
              :initial-notes="voiceNotes"
            />

            <!-- Tags -->
            <div class="order-4 bg-white rounded-lg shadow-xs p-4 sm:p-6 ml-more">
              <h2 class="text-lg font-semibold text-surface-900 mb-4">{{ $t('Tags') }}</h2>
              <TagInput :media-id="media.id" :initial-tags="media.tags || []" />
            </div>

            <!-- Détection de visages (100% navigateur, face-api.js) -->
            <div
              v-if="supportsFaces && canEditFaces && (detecting || detectError || notScanned)"
              class="order-7 bg-white rounded-lg shadow-xs p-4 ml-more"
            >
              <div v-if="detecting" class="flex items-center gap-3">
                <svg class="animate-spin h-5 w-5 text-brand-600" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                  <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                  <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                </svg>
                <div>
                  <p class="text-sm font-medium text-surface-900">{{ $t('Détection en cours…') }}</p>
                  <p class="text-xs text-surface-500">{{ detectProgress || $t('Analyse de la photo') }}</p>
                </div>
              </div>

              <div v-else>
                <div v-if="detectError" class="mb-3 text-sm text-red-600 dark:text-red-400">
                  {{ detectError }}
                </div>
                <button
                  @click="runDetection"
                  class="w-full inline-flex items-center justify-center gap-2 px-4 py-2 bg-action text-white rounded-lg text-sm font-medium hover:bg-action-hover transition"
                >
                  <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z" />
                  </svg>
                  {{ detectError ? $t('Réessayer') : $t('Détecter les visages') }}
                </button>
                <p class="mt-2 text-xs text-surface-400">
                  {{ serverFaces ? $t('Analyse sur le serveur (InsightFace) : quelques secondes.') : $t('Analyse locale dans votre navigateur (~12 Mo de modèles au premier lancement).') }}
                </p>
              </div>
            </div>

            <!-- Vision AI Status -->
            <VisionStatusBadge
              class="order-7 ml-more"
              v-if="supportsFaces && !detecting && !detectError && !notScanned"
              :media-id="media.id"
              :initial-status="media.metadata?.vision_status"
              :initial-faces-count="media.metadata?.vision_faces_count || 0"
              :initial-error="media.metadata?.vision_error"
              :can-rerun="canEditFaces"
              @rerun="runDetection"
            />
            <!-- « Personne de connu ici » : visages d'arrière-plan d'un monument,
                 d'une foule… → leurs cadres retirés d'un clic (identifiés gardés). -->
            <button
              v-if="unidentifiedCount > 0 && !detecting"
              type="button"
              class="order-2 w-full inline-flex items-center justify-center gap-2 px-3 py-2 rounded-lg border border-surface-300 text-sm font-medium text-surface-700 hover:bg-surface-50"
              :disabled="markingStrangers"
              @click="markNoKnownFaces"
            >
              <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M18.364 18.364A9 9 0 005.636 5.636m12.728 12.728A9 9 0 015.636 5.636m12.728 12.728L5.636 5.636" /></svg>
              {{ $tc('Personne de connu ici (:count visage)|Personne de connu ici (:count visages)', unidentifiedCount) }}
            </button>

            <!-- Admin : tout recommencer (cadres non identifiés effacés,
                 détection et identification refaites, identifiés conservés). -->
            <button
              v-if="supportsFaces && serverFaces && isAdmin && !detecting"
              type="button"
              class="order-8 w-full text-xs font-medium text-surface-500 hover:text-brand-700 underline underline-offset-2 ml-more"
              @click="forceDetection"
            >
              {{ $t('Tout recommencer sur cette photo (admin)') }}
            </button>

            <!-- Face Match Panel -->
            <FaceMatchPanel
              data-guide="face-panel"
              class="order-first"
              v-if="selectedFace"
              :key="selectedFace.id"
              :face="selectedFace"
              :media-id="media.id"
              @matched="handleFaceMatched"
              @dismissed="handleFaceDismissed"
              @reset="handleFaceReset"
              @close="selectedFace = null"
            />

            <!-- Vision AI Labels -->
            <VisionLabels
              class="order-7 ml-more"
              v-if="media.type === 'photo' && media.metadata?.vision_labels"
              :labels="media.metadata.vision_labels"
            />

            <!-- People -->
            <PersonInput
              data-tour="people"
              class="order-1"
              :media-id="media.id"
              :initial-people="media.people || []"
              :album-people="albumPeople"
              @people-updated="(list) => (mediaPeople = list)"
            />

            <!-- Moments de frise : ceux qui utilisent déjà la photo, et
                 « En faire un moment » (pour qui, puis formulaire pré-rempli). -->
            <div
              v-if="(media.type === 'photo' || media.type === 'document') && (moments.length || canMakeMoment || canAddToMoment)"
              class="order-2 bg-white rounded-xl border border-surface-200 shadow-xs p-4 sm:p-6"
            >
              <div class="flex items-center justify-between gap-3" :class="moments.length ? 'mb-3' : ''">
                <h2 class="text-lg font-semibold text-surface-900">{{ $t('Moments') }}</h2>
                <div class="flex flex-wrap items-center justify-end gap-x-4 gap-y-1">
                  <button
                    v-if="canAddToMoment"
                    type="button"
                    class="max-sm:min-h-10 text-sm font-semibold text-brand-700 dark:text-brand-400 hover:underline"
                    data-tour="add-to-moment"
                    @click="showAddToMoment = true"
                  >
                    {{ $t('+ Ajouter à un moment') }}
                  </button>
                  <button
                    v-if="canMakeMoment && media.type === 'photo'"
                    type="button"
                    class="max-sm:min-h-10 text-sm font-semibold text-brand-700 dark:text-brand-400 hover:underline"
                    @click="showMakeMoment = true"
                  >
                    {{ $t('+ En faire un moment') }}
                  </button>
                </div>
              </div>
              <ul v-if="moments.length" class="space-y-1.5">
                <li v-for="m in moments" :key="m.id">
                  <Link :href="momentUrl(m.person.id, m.moment)" class="flex items-baseline gap-2 text-sm hover:underline">
                    <span class="text-surface-900 font-medium">« {{ m.title }} »</span>
                    <span class="text-surface-500">— {{ m.person.name }}{{ m.date ? ', ' + formatDate(m.date) : '' }}</span>
                  </Link>
                </li>
              </ul>
              <p v-else class="text-sm text-surface-500 mt-1">
                {{ media.type === 'document'
                  ? $t('Rangez ce document dans un moment de la frise d’une personne : sa naissance, un métier, un mariage…')
                  : $t("Faites de cette photo un moment de la frise d'une personne (mariage, voyage, fête…).") }}
              </p>
            </div>

            <!-- « Ajouter à la fiche » : propriétaire du média ou admin -->
            <FichePanel
              class="order-7 ml-more"
              v-if="isOwner || isAdmin"
              :key="mediaPeople.map((p) => p.id).join()"
              :media-id="media.id"
              :initial-people="mediaPeople"
            />

            <!-- Geolocation -->
            <GeolocationEditor
              ref="geo"
              class="order-5 ml-more"
              :can-edit="canEditFaces"
              :media-id="media.id"
              :latitude="media.metadata?.latitude"
              :longitude="media.metadata?.longitude"
              :place="place"
              @changed="onPlaceChanged"
            />

            <!-- Historique des corrections (date, lieu, visages) -->
            <MediaHistory v-if="history.length" class="order-8 ml-more" :changes="history" />

            <!-- Actions -->
            <div class="order-9 bg-white rounded-lg shadow-xs p-4 sm:p-6 ml-more">
              <h2 class="text-lg font-semibold text-surface-900 mb-4">{{ $t('Actions') }}</h2>
              <div class="space-y-2">
                <a
                  :href="`/media/${media.id}/download`"
                  class="w-full inline-flex items-center justify-center px-4 py-2 border border-surface-300 rounded-lg text-sm font-medium text-surface-700 bg-white hover:bg-surface-50 transition"
                >
                  <svg class="w-4 h-4 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4" />
                  </svg>
                  {{ $t('Télécharger') }}
                </a>

                <button
                  @click="deleteMedia"
                  class="w-full inline-flex items-center justify-center px-4 py-2 border border-red-300 dark:border-red-500/40 rounded-lg text-sm font-medium text-red-700 dark:text-red-300 bg-white hover:bg-red-50 dark:hover:bg-red-500/10 transition"
                >
                  <svg class="w-4 h-4 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                  </svg>
                  {{ $t('Supprimer') }}
                </button>
              </div>
            </div>
          </div>
        </div>

        <!-- Bas de page (après un long document) : passer au précédent /
             suivant de l'album sans remonter. -->
        <nav v-if="albumNav && (albumNav.prev || albumNav.next)" class="mt-6 grid grid-cols-2 gap-3" :aria-label="$t('Dans l’album :name', { name: albumNav.album.name })">
          <Link
            v-if="albumNav.prev"
            :href="albumNavHref(albumNav.prev)"
            replace
            class="flex items-center gap-3 min-w-0 rounded-xl border border-surface-200 bg-white p-3 hover:border-brand-400 transition"
          >
            <svg class="w-5 h-5 shrink-0 text-surface-500" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7" /></svg>
            <img v-if="albumNav.prev.thumbnail_url" :src="albumNav.prev.thumbnail_url" alt="" class="hidden sm:block w-12 h-12 rounded-md object-cover bg-surface-100 shrink-0" loading="lazy" @error="$event.target.style.display = 'none'" />
            <span class="min-w-0">
              <span class="block text-xs text-surface-500">{{ $t('Précédent') }}</span>
              <span class="block text-sm font-semibold text-surface-900 truncate">{{ albumNav.prev.title }}</span>
            </span>
          </Link>
          <span v-else></span>
          <Link
            v-if="albumNav.next"
            :href="albumNavHref(albumNav.next)"
            replace
            class="flex items-center justify-end gap-3 min-w-0 rounded-xl border border-surface-200 bg-white p-3 text-right hover:border-brand-400 transition"
          >
            <span class="min-w-0">
              <span class="block text-xs text-surface-500">{{ $t('Suivant') }}</span>
              <span class="block text-sm font-semibold text-surface-900 truncate">{{ albumNav.next.title }}</span>
            </span>
            <img v-if="albumNav.next.thumbnail_url" :src="albumNav.next.thumbnail_url" alt="" class="hidden sm:block w-12 h-12 rounded-md object-cover bg-surface-100 shrink-0" loading="lazy" @error="$event.target.style.display = 'none'" />
            <svg class="w-5 h-5 shrink-0 text-surface-500" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7" /></svg>
          </Link>
        </nav>
      </div>
    </div>
    <AddToMomentModal
      :open="showAddToMoment"
      :media-id="media.id"
      @close="showAddToMoment = false"
      @added="router.reload({ only: ['moments'] })"
    />
    <MomentFromPhotos
      :open="showMakeMoment"
      :photos="[{ id: media.id, thumbnail_url: smallThumbUrl(media), taken_at: media.taken_at }]"
      :people="(mediaPeople || []).filter((p) => !p.restricted)"
      :prefill="{ title: media.title || '', latitude: media.metadata?.latitude ?? null, longitude: media.metadata?.longitude ?? null }"
      @close="showMakeMoment = false"
      @saved="router.reload({ only: ['moments'] })"
    />
    <OriginalViewer
      v-if="viewingOriginal"
      :original-url="showScan ? `/media/${media.id}/file/scan-full` : media.url"
      :preview-url="shownPhotoUrl"
      :width="media.width"
      :height="media.height"
      :title="media.title || media.original_name"
      :faces="media.detected_faces || []"
      :can-edit="canEditFaces"
      @close="viewingOriginal = false"
      @face-click="openFaceFromViewer"
    />
  </AppLayout>
</template>

<script setup>
import { ref, computed, nextTick, defineAsyncComponent, watch, onMounted, onUnmounted } from 'vue';
import { Head, router, Link, usePage } from '@inertiajs/vue3';
import PersonAvatar from '@/Components/PersonAvatar.vue';
import AddToMomentModal from '@/Components/AddToMomentModal.vue';
import { momentUrl } from '@/utils/momentLink';
import AppLayout from '@/Layouts/AppLayout.vue';
import TagInput from '@/Components/TagInput.vue';
import PersonInput from '@/Components/PersonInput.vue';
import FichePanel from '@/Components/FichePanel.vue';
import GeolocationEditor from '@/Components/GeolocationEditor.vue';
import MediaHistory from '@/Components/MediaHistory.vue';
import MediaInfoEditor from '@/Components/MediaInfoEditor.vue';
import DocumentReader from '@/Components/DocumentReader.vue';
import FaceDetectionOverlay from '@/Components/FaceDetectionOverlay.vue';
import KinshipLine from '@/Components/KinshipLine.vue';
import FaceMatchPanel from '@/Components/FaceMatchPanel.vue';
import OriginalViewer from '@/Components/OriginalViewer.vue';
import VisionStatusBadge from '@/Components/VisionStatusBadge.vue';
import VisionLabels from '@/Components/VisionLabels.vue';
import VoiceNotesPanel from '@/Components/VoiceNotesPanel.vue';
import MomentFromPhotos from '@/Components/MomentFromPhotos.vue';
import VideoPlayer from '@/Components/VideoPlayer.vue';
import { useFaceDetection } from '@/Composables/useFaceDetection';
import { useToast } from '@/Composables/useToast';
import { useConfirm } from '@/Composables/useConfirm';
import { apiError } from '@/utils/apiError';
import { formatFileSize, formatDuration, formatDate, formatMediaDate } from '@/utils/format';
import { backTarget, previousUrl } from '@/utils/navigation';
import { conversionUrl, displayUrl, webVideoUrl, thumbnailUrl as smallThumbUrl } from '@/utils/media';
import axios from 'axios';
import { t } from '@/i18n';
import Trans from '@/Components/Trans.vue';

// Éditeur de découpe : chargé seulement pour une vidéo. (VideoPlayer, lui,
// reste importé statiquement — il est minuscule et charge Plyr à son
// montage : un composant asynchrone ne dépendant que du cœur de Vue
// poussait Rolldown à scinder Vue dans un chunk à part, +7 ko gzip sur
// toutes les pages.)
const VideoClipEditor = defineAsyncComponent(() => import('@/Components/VideoClipEditor.vue'));

const toast = useToast();
const { confirm } = useConfirm();

const props = defineProps({
  media: {
    type: Object,
    required: true,
  },
  // Ouvert depuis un album (?album=…) : { album: { id, name }, position,
  // total, prev, next } — prev/next : { id, type, title, thumbnail_url } ou null.
  albumNav: {
    type: Object,
    default: null,
  },
  // Commune où le média a été pris (« Sampigny »), si on la connaît.
  place: {
    type: String,
    default: null,
  },
  // Partages avec une branche de l'arbre : [{ id, person: { id, name }, include_spouses }]
  branchShares: {
    type: Array,
    default: () => [],
  },
  albumPeople: {
    type: Array,
    default: () => [],
  },
  // Moments de frise utilisant cette photo : [{ id, title, date, person }]
  moments: {
    type: Array,
    default: () => [],
  },
  voiceNotes: {
    type: Array,
    default: () => [],
  },
  // Droits du visiteur : { edit_details } (date, lieu, visages).
  can: {
    type: Object,
    default: () => ({}),
  },
  // Historique des corrections (date, lieu, visages), plus récent d'abord.
  history: {
    type: Array,
    default: () => [],
  },
  // Ajouté à la fiche du viewer par quelqu'un, en attente de sa décision.
  ficheRequest: {
    type: Object,
    default: null,
  },
  // Vidéo découpée : personnes de tous ses clips [{ id, name, avatar_url, clips_count }]
  clipPeople: {
    type: Array,
    default: () => [],
  },
  // Document : texte découpé (pages, langues), doutes, versions (DocumentTextController::reader).
  reader: {
    type: Object,
    default: null,
  },
  // Albums où se trouve ce média (ceux que le lecteur peut ouvrir) [{ id, name }].
  albums: {
    type: Array,
    default: () => [],
  },
  // Histoires qui citent ce document [{ id, title }].
  stories: {
    type: Array,
    default: () => [],
  },
});

// ---- Feuilleter l'album (précédent / suivant) -----------------------------
// Chaque pas REMPLACE l'entrée d'historique : « Retour » (ou le retour du
// navigateur) ramène à l'album, pas au média d'avant.
const albumNavHref = (item) => `/media/${item.id}?album=${props.albumNav.album.id}`;
const goToAlbumItem = (item) => {
  if (item) router.visit(albumNavHref(item), { replace: true });
};

// Arrivé de la page de l'album (directement ou de média en média) : le
// retour arrière du navigateur y ramène, scroll compris. Sinon on y va.
const ALBUM_BACK_KEY = 'ml:nav:album-back';
const cameFromAlbum = (() => {
  if (!props.albumNav) return false;
  const albumHref = `/albums/${props.albumNav.album.id}`;
  try {
    const prev = previousUrl() || '';
    if (prev === albumHref || prev.startsWith(`${albumHref}?`) || prev.startsWith(`${albumHref}#`)) {
      window.sessionStorage.setItem(ALBUM_BACK_KEY, albumHref);
      return true;
    }
    if (prev.startsWith('/media/') && window.sessionStorage.getItem(ALBUM_BACK_KEY) === albumHref) return true;
    window.sessionStorage.removeItem(ALBUM_BACK_KEY);
  } catch {
    // sessionStorage indisponible : on retournera à l'album par un lien.
  }
  return false;
})();

// Bouton « Retour » : page précédente dans l'app (history.back() restaure
// le scroll de la galerie), sinon la galerie « Mes photos ».
const back = props.albumNav
  ? { href: `/albums/${props.albumNav.album.id}`, label: t("Retour à l'album"), useHistory: cameFromAlbum }
  : backTarget('/media', t('Retour à mes photos'));
const goBack = () => {
  if (back.useHistory && window.history.length > 1) {
    window.history.back();
  } else {
    router.visit(back.href);
  }
};

// Clavier : ← / → (sauf en saisie, dans le lecteur vidéo ou une fenêtre ouverte).
const isTyping = (el) => !!el && (el.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(el.tagName));
const onAlbumKeydown = (e) => {
  if (!props.albumNav || e.defaultPrevented || e.altKey || e.ctrlKey || e.metaKey || e.shiftKey) return;
  if (e.key !== 'ArrowLeft' && e.key !== 'ArrowRight') return;
  if (isTyping(e.target) || isTyping(document.activeElement)) return;
  if (e.target?.closest?.('.plyr, video, [role="slider"]')) return;
  if (viewingOriginal.value || document.querySelector('.pswp--open, [role="dialog"]')) return;
  const item = e.key === 'ArrowLeft' ? props.albumNav.prev : props.albumNav.next;
  if (item) {
    e.preventDefault();
    goToAlbumItem(item);
  }
};
onMounted(() => window.addEventListener('keydown', onAlbumKeydown));
onUnmounted(() => window.removeEventListener('keydown', onAlbumKeydown));

// Téléphone : glisser vers la gauche / la droite. Pas quand le geste sert à
// autre chose : champ de saisie, lecteur vidéo, zone qui défile de côté (page
// de document agrandie, frise…), page zoomée, dessin d'un visage.
const swipeBlockedAt = (el) => {
  for (let n = el; n && n !== document.body; n = n.parentElement) {
    if (n.matches?.('input, textarea, select, video, [contenteditable="true"], .plyr, [data-no-swipe]')) return true;
    if (n.scrollWidth > n.clientWidth + 1 && ['auto', 'scroll'].includes(getComputedStyle(n).overflowX)) return true;
  }
  return false;
};
let touchStart = null;
const onTouchStart = (e) => {
  touchStart = props.albumNav && e.touches.length === 1 && !addingFace.value
    ? { x: e.touches[0].clientX, y: e.touches[0].clientY, at: Date.now(), target: e.target }
    : null;
};
const onTouchEnd = (e) => {
  const start = touchStart;
  touchStart = null;
  const end = e.changedTouches?.[0];
  if (!start || !end) return;
  const dx = end.clientX - start.x;
  const dy = end.clientY - start.y;
  if (Math.abs(dx) < 70 || Math.abs(dx) < 2 * Math.abs(dy) || Date.now() - start.at > 800) return;
  if ((window.visualViewport?.scale ?? 1) > 1.01 || window.getSelection?.()?.toString()) return;
  if (swipeBlockedAt(start.target)) return;
  goToAlbumItem(dx < 0 ? props.albumNav.next : props.albumNav.prev);
};

// Personnes identifiées (mises à jour par PersonInput) pour « Sur les fiches ».
const mediaPeople = ref([...(props.media.people || [])]);

// Ma décision sur l'affichage de ce média sur ma fiche.
const ficheAsked = ref(Boolean(props.ficheRequest));
const decideFiche = async (publish) => {
  try {
    const { data } = await axios.post(`/media/${props.media.id}/fiche-decision`, { publish });
    ficheAsked.value = false;
    toast.success(data.message);
  } catch (error) {
    toast.error(apiError(error, t('Impossible d’enregistrer ton choix.')));
  }
};

const selectedFace = ref(null);

// Visionneuse de l'original (zoom) ; un clic sur un visage la ferme et ouvre
// le panneau d'identification.
const viewingOriginal = ref(false);
const openFaceFromViewer = (face) => {
  viewingOriginal.value = false;
  handleFaceClick(face);
};

// Corrections (date, lieu, visages) : tout membre qui voit la photo, sauf
// l'invité temporaire — journalisées et annulables (historique en bas).
const isOwner = computed(() => props.media.user_id === usePage().props.auth?.user?.id);
const isAdmin = computed(() => usePage().props.auth?.user?.role === 'admin');
// « En faire un moment » : tout membre (pas un invité temporaire).
// « Ajouter à un moment » : tout membre qui peut compléter la frise (les
// personnes identifiées sont proposées d'emblée, les autres se cherchent).
const showAddToMoment = ref(false);
const canAddToMoment = computed(() => {
  const u = usePage().props.auth?.user;
  return !!u && !u.is_guest && !u.simple_mode && (props.media.type === 'photo' || props.media.type === 'document');
});

const canMakeMoment = computed(() => {
  const u = usePage().props.auth?.user;
  return !!u && !u.is_guest && !u.simple_mode;
});
const showMakeMoment = ref(false);
const canEditFaces = computed(() => props.can?.edit_details ?? (isOwner.value || isAdmin.value));
// Arrivée par le crayon de la visionneuse (?edit=1) : informations ouvertes
// en modification. Le paramètre est retiré de l'adresse aussitôt, pour qu'un
// rechargement ou un retour arrière ne rouvre pas le formulaire.
const editOnOpen = typeof window !== 'undefined' && new URLSearchParams(window.location.search).get('edit') === '1';
if (editOnOpen) {
  const url = new URL(window.location.href);
  url.searchParams.delete('edit');
  window.history.replaceState(window.history.state, '', url);
}

// Référence au lecteur vidéo (pour capturer le temps courant dans l'éditeur de découpe).
const playerRef = ref(null);
const playerGetCurrentTime = () => playerRef.value?.getCurrentTime?.() ?? 0;

// Vidéo : l'image affichée dans le lecteur devient la miniature (et l'image
// où l'on cherche les visages) ; les cadres de l'ancienne image sont effacés.
const settingFrame = ref(false);
const useCurrentFrame = async () => {
  const time = playerGetCurrentTime();
  const ok = await confirm({
    title: t('Changer l’image de la vidéo ?'),
    message: t('L’image à :time devient la miniature. Les cadres de visages actuels sont effacés et les visages sont recherchés sur la nouvelle image ; les personnes déjà identifiées restent sur la vidéo.', { time: formatDuration(time) }),
    confirmLabel: t('Utiliser cette image'),
  });
  if (!ok) return;
  settingFrame.value = true;
  try {
    // L'URL porte la version de la miniature (`?v=`) : elle change dès qu'elle est refaite.
    const thumbOf = (m) => (m.conversions || []).find((c) => c.conversion_name === 'medium')?.url || null;
    const before = thumbOf(props.media);
    const { data } = await axios.post(`/media/${props.media.id}/video-frame`, { time });
    toast.success(data.message);
    // Refaire les miniatures demande de relire la vidéo (plus ou moins long
    // selon sa taille) : on recharge jusqu'à voir la nouvelle image, 2 min au plus.
    const started = Date.now();
    const poll = () => router.reload({
      only: ['media'],
      onFinish: () => {
        if (thumbOf(props.media) !== before) {
          settingFrame.value = false;
          toast.success(t('Nouvelle miniature prête.'));
        } else if (Date.now() - started < 120000) {
          setTimeout(poll, 3000);
        } else {
          settingFrame.value = false;
          toast.info(t('La miniature est encore en préparation : elle apparaîtra d’ici quelques minutes.'));
        }
      },
    });
    setTimeout(poll, 3000);
  } catch (error) {
    settingFrame.value = false;
    toast.error(apiError(error, t('Impossible de changer l’image.')));
  }
};
const playerSeekTo = (time) => playerRef.value?.seekTo?.(time);

// Vignette d'un clip (conversion small/thumbnail, sinon l'original).
const clipThumb = (clip) => conversionUrl(clip, 'small', 'thumbnail', 'medium') || clip.url || null;

// Photo affichée : conversion large/medium plutôt que l'original (plusieurs
// Mo). Les cadres des visages sont en % : indépendants de la résolution.
// L'original reste accessible via « Télécharger ».
const photoUrl = computed(() => displayUrl(props.media));

// PDF : ses pages converties en images (page-001, page-002…), dans l'ordre.
const pdfPages = computed(() => (props.media.conversions || [])
  .filter((c) => c.conversion_name?.startsWith('page-') && c.url)
  .sort((a, b) => a.conversion_name.localeCompare(b.conversion_name)));
// Liseuse : les pages du PDF, ou l'image du document elle-même.
const docPages = computed(() => (pdfPages.value.length
  ? pdfPages.value.map((c, i) => ({ n: i + 1, url: c.url }))
  : (props.media.type === 'photo' && photoUrl.value ? [{ n: 1, url: photoUrl.value }] : [])));
// ---- Quand et où, sous le titre ------------------------------------------------
const info = ref(null);
const geo = ref(null);
const showMore = ref(editOnOpen);
const editInfo = async () => {
  showMore.value = true;
  await nextTick();
  info.value?.edit();
  document.querySelector('[data-tour="info"]')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
};
const located = ref({
  point: props.media.metadata?.latitude != null && props.media.metadata?.longitude != null
    ? { lat: Number(props.media.metadata.latitude), lng: Number(props.media.metadata.longitude) } : null,
  place: props.place,
});
const onPlaceChanged = (value) => { located.value = value; };
const whenText = computed(() => formatMediaDate(props.media));
const where = computed(() => (located.value.point ? located.value.place || t('Voir sur la carte') : null));
const whereHref = computed(() => `/map?point=${located.value.point.lat.toFixed(5)},${located.value.point.lng.toFixed(5)}`);

const scrollToDetails = () => document.getElementById('doc-details')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
// Photo retouchée : afficher le scan d'origine plutôt que la retouche.
const showScan = ref(false);
const shownPhotoUrl = computed(() => (showScan.value && props.media.retouched ? `/media/${props.media.id}/file/scan` : photoUrl.value));

// Détection de visages : côté serveur (InsightFace) ou, à défaut, dans le
// navigateur (face-api, chargé seulement s'il sert).
const serverFaces = computed(() => usePage().props.faces_engine === 'insightface');

// Visages encore à identifier sur la photo (ni nommés, ni écartés).
const unidentifiedCount = computed(() => (props.media.detected_faces || [])
  .filter((f) => f.status === 'unmatched' && !f.person_id).length);
const markingStrangers = ref(false);
async function markNoKnownFaces() {
  markingStrangers.value = true;
  try {
    await axios.post('/vision/no-known-faces', { media_ids: [props.media.id] });
    router.reload({ only: ['media'], preserveScroll: true });
  } finally {
    markingStrangers.value = false;
  }
}
const browserDetection = useFaceDetection();
const { detectFaces, computeDescriptorForRegion } = browserDetection;
const serverDetecting = ref(false);
const serverError = ref(null);
const detecting = computed(() => serverDetecting.value || browserDetection.loading.value);
const detectProgress = computed(() => (serverDetecting.value ? t('Analyse sur le serveur…') : browserDetection.progress.value));
const detectError = computed(() => serverError.value || browserDetection.error.value);

// Ajout manuel d'un visage (dessin d'une zone).
const addingFace = ref(false);
const savingFace = ref(false);

const handleRegionDrawn = async (box) => {
  savingFace.value = true;
  try {
    // Serveur : l'empreinte est calculée par le service sur la zone.
    // Navigateur : sur l'image proxy même-origine (canvas non tainté).
    const embedding = serverFaces.value
      ? null
      : await computeDescriptorForRegion(`/vision/media/${props.media.id}/image?conversion=medium`, box);
    await axios.post(`/vision/media/${props.media.id}/faces/add`, {
      bounding_box: box,
      ...(embedding ? { embedding } : {}),
    });
    addingFace.value = false;
    router.reload();
  } catch (e) {
    console.error('Ajout de visage échoué :', e);
  } finally {
    savingFace.value = false;
  }
};

// La détection de visages marche sur photos ET vidéos (via l'image extraite).
const supportsFaces = computed(() => ['photo', 'video'].includes(props.media.type));

// Image support des cadres de visages : la photo affichée (conversion
// large/medium) pour une photo, la frame extraite (conversion medium) pour
// une vidéo.
const faceImageUrl = computed(() =>
  props.media.type === 'video' ? thumbnailUrl.value : photoUrl.value
);

const notScanned = computed(
  () => supportsFaces.value && props.media.metadata?.vision_status !== 'completed'
);

// Admin : « forcer » = repartir d'une détection propre (après confirmation).
const forceDetection = async () => {
  const ok = await confirm({
    title: t('Tout recommencer sur cette photo ?'),
    message: t('Les cadres non identifiés sont effacés, puis la détection et l’identification automatique sont refaites. Les personnes validées (à la main ou par une quête) sont conservées ; un nom posé automatiquement là où plus aucun visage n’est vu est retiré.'),
    confirmLabel: t('Recommencer'),
    danger: true,
  });
  if (ok) await runDetection(true);
};

const runDetection = async (force = false) => {
  // Serveur : ajoute les visages manquants sans rien effacer (sauf « forcer »).
  if (serverFaces.value) {
    serverDetecting.value = true;
    serverError.value = null;
    try {
      await axios.post(`/vision/media/${props.media.id}/analyze`, force === true ? { force: true } : {});
      router.reload();
    } catch (e) {
      serverError.value = apiError(e, t("L'analyse des visages a échoué. Réessayez dans un instant."));
    } finally {
      serverDetecting.value = false;
    }
    return;
  }
  try {
    // On détecte sur la conversion medium (même origine → pas de canvas tainted).
    const proxyUrl = `/vision/media/${props.media.id}/image?conversion=medium`;
    const faces = await detectFaces(proxyUrl);
    await axios.post(`/vision/media/${props.media.id}/faces`, { faces });
    router.reload();
  } catch (e) {
    // L'erreur est déjà exposée via detectError (composable).
    console.error('Détection des visages échouée :', e);
  }
};

// Partages avec une branche : retirer un partage (propriétaire).
const branchList = ref([...props.branchShares]);
watch(() => props.branchShares, (v) => { branchList.value = [...v]; });
const removeBranch = async (b) => {
  await axios.delete(`/branch-shares/${b.id}`);
  branchList.value = branchList.value.filter((x) => x.id !== b.id);
};

// Vidéo en cours de conversion : la page se recharge seule (média seulement)
// toutes les 20 s jusqu'à ce qu'elle soit lisible.
let convertingTimer = null;
const watchConversion = () => {
  clearInterval(convertingTimer);
  if (!props.media.converting) return;
  convertingTimer = setInterval(() => router.reload({ only: ['media'] }), 20000);
};
watch(() => props.media.converting, watchConversion, { immediate: true });
onUnmounted(() => clearInterval(convertingTimer));

// Poster URL for the video player (medium or small conversion thumbnail)
const thumbnailUrl = computed(() => conversionUrl(props.media, 'medium', 'small', 'thumbnail'));

// Source du lecteur : la version web transcodée (MP4 H.264) si elle existe,
// sinon l'original (les .mkv/.avi/HEVC ne se lisent pas nativement)
const videoUrl = computed(() => webVideoUrl(props.media));

const handleMediaUpdated = (updatedMedia) => {
  router.reload();
};

// Le fil de la personne touchée sur la photo, un visage à la fois.
const faceLine = ref(null);
const showFaceLine = async (face) => {
  const id = face.person?.id;
  faceLine.value = null;
  const mine = usePage().props.auth?.user?.person_id;
  if (!id || !mine || id === mine) return;
  try {
    const { data } = await axios.get(`/people/${id}/kinship`);
    if (data.line) faceLine.value = { person: face.person, relation: data.relation_label, line: data.line };
    await nextTick();
    document.getElementById('face-line')?.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
  } catch {
    // Pas de lien à montrer : la page reste telle quelle.
  }
};

const handleFaceClick = (face) => {
  showFaceLine(face);
  if (!canEditFaces.value) return;
  // Matché, non-matché OU rejeté : on ouvre le panneau (permet de corriger,
  // ré-identifier ou ignorer). `rejected` = visage désassocié « collant »
  // (issue #30) : il reste un carré cliquable pour pouvoir l'ignorer/re-tagger.
  if (['unmatched', 'matched', 'rejected'].includes(face.status)) {
    selectedFace.value = face;
    // Le panneau s'ouvre en tête de la colonne de droite : on s'assure qu'il
    // est visible (petits écrans d'ordinateur, page déjà défilée).
    nextTick(() => document.querySelector('[data-guide="face-panel"]')?.scrollIntoView({ block: 'nearest', behavior: 'smooth' }));
  }
};

const handleFaceMatched = () => {
  selectedFace.value = null;
  router.reload();
};

const handleFaceDismissed = () => {
  selectedFace.value = null;
  router.reload();
};

const handleFaceReset = () => {
  selectedFace.value = null;
  router.reload();
};

const deleteMedia = async () => {
  // Suppression douce : le média part dans la corbeille (restaurable).
  const message = {
    photo: t('Êtes-vous sûr de vouloir supprimer ce média ? La photo ira dans la corbeille.'),
    video: t('Êtes-vous sûr de vouloir supprimer ce média ? La vidéo ira dans la corbeille.'),
    document: t('Êtes-vous sûr de vouloir supprimer ce média ? Le document ira dans la corbeille.'),
  }[props.media.type] || t('Êtes-vous sûr de vouloir supprimer ce média ? Le média ira dans la corbeille.');
  const ok = await confirm({
    title: t('Supprimer ce média'),
    message,
    confirmLabel: t('Supprimer'),
    danger: true,
  });
  if (!ok) return;

  try {
    await axios.delete(`/media/${props.media.id}`);
    router.visit('/media');
  } catch (error) {
    toast.error(apiError(error, t('Erreur lors de la suppression.')));
  }
};
</script>

<style>
.ml-fact {
  display: inline-flex; align-items: center; gap: .4rem; min-height: 40px; max-width: 100%;
  padding: 0 .85rem; border-radius: 999px; border: 1px solid var(--color-surface-200);
  background: var(--color-white); color: var(--color-surface-800); font-size: 14px; font-weight: 600;
}
a.ml-fact:hover, button.ml-fact:hover { border-color: var(--color-brand-500); }
.ml-fact.is-missing { border-style: dashed; border-color: var(--color-surface-400); color: var(--color-brand-800); }
[data-theme='dark'] .ml-fact.is-missing { color: var(--color-brand-300); }
@media (max-width: 639px) { :not(.ml-more-open) > .ml-more { display: none !important; } }
</style>
