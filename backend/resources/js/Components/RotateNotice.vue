<template>
  <!-- Téléphone à l'horizontale : l'application s'utilise à la verticale.
       Restent permis dans ce sens : une photo en grand, un diaporama, une vidéo
       (éléments marqués `data-landscape-ok`, PhotoSwipe, plein écran). -->
  <div class="rotate-notice fixed inset-0 z-[200] bg-page flex-col items-center justify-center gap-3 px-6 text-center" role="status">
    <svg class="w-12 h-12 text-brand-600" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24" aria-hidden="true">
      <rect x="7" y="2.5" width="10" height="19" rx="2" /><path d="M11 18.5h2" />
    </svg>
    <p class="text-display text-xl text-surface-900">{{ $t('Remettez votre téléphone à la verticale') }}</p>
    <p class="text-sm text-surface-600">{{ $t('Les photos, vidéos et diaporamas ouverts en grand marchent dans les deux sens.') }}</p>
  </div>
</template>

<style>
.rotate-notice { display: none; }
/* Largeur minimale : un clavier ouvert rend un téléphone VERTICAL plus large
   que haut. Hauteur maximale : jamais une tablette ni un ordinateur. */
@media (orientation: landscape) and (min-width: 560px) and (max-width: 960px) and (max-height: 500px) and (pointer: coarse) {
  html:not(:has(.pswp--open, [data-landscape-ok], :fullscreen)) .rotate-notice { display: flex; }
}
</style>
