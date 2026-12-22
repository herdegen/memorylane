<template>
  <Teleport to="body">
    <div
      class="fixed inset-0 z-50 overflow-y-auto"
      role="dialog"
      aria-modal="true"
      :aria-labelledby="title ? titleId : labelledby"
    >
      <!-- Backdrop -->
      <div class="fixed inset-0 bg-surface-900/50 transition-opacity" @click="$emit('close')"></div>

      <!-- Panneau -->
      <div class="flex min-h-full items-center justify-center p-4">
        <div
          ref="panel"
          tabindex="-1"
          class="outline-hidden relative w-full transform overflow-hidden rounded-modal bg-white text-left shadow-warm-lg flex flex-col max-h-[calc(100dvh-2rem)]"
          :class="[maxWidthClass, panelClass]"
          @click.stop
        >
          <!-- En-tête standard (aria-labelledby câblé automatiquement) -->
          <div v-if="title" class="shrink-0 bg-white pl-6 pr-2 py-2 min-h-14 border-b border-surface-200 flex items-center gap-3">
            <h3 :id="titleId" class="flex-1 min-w-0 text-lg font-semibold text-surface-900">
              {{ title }}
            </h3>
            <!-- Contenu additionnel à droite du titre (compteur…) -->
            <slot name="header-extra" />
            <button
              type="button"
              data-modal-close
              class="shrink-0 w-11 h-11 rounded-full flex items-center justify-center text-surface-500 hover:text-surface-900 hover:bg-surface-100"
              :aria-label="$t('Fermer')"
              @click="$emit('close')"
            >
              <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" d="M6 18L18 6M6 6l12 12" /></svg>
            </button>
          </div>

          <!-- Seul le contenu défile : en-tête et boutons restent toujours à
               l'écran, même sur un petit téléphone (la fenêtre ne dépasse
               jamais la hauteur de l'écran). -->
          <div class="flex-1 min-h-0 overflow-y-auto overscroll-contain">
            <slot />
          </div>

          <!-- Pied standard (boutons d'action) -->
          <div v-if="$slots.footer" class="shrink-0 bg-surface-50 px-6 py-4 flex justify-end gap-3">
            <slot name="footer" />
          </div>
        </div>
      </div>
    </div>
  </Teleport>
</template>

<script>
// Compteur module pour générer un id de titre unique par instance.
let titleUid = 0;
</script>

<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
// Pile partagée avec BottomSheet : Échap et verrou de défilement communs.
import { pushOverlay, popOverlay, isTopOverlay } from '@/utils/modalStack';

// Enveloppe commune de toutes les modales : Teleport vers <body>, backdrop,
// fermeture à Échap et au clic hors panneau, focus initial + restitution du
// focus à la fermeture, cycle de tabulation confiné au panneau, verrou du
// scroll de la page. Le parent monte/démonte la modale en v-if et écoute @close.
const props = defineProps({
  // Largeur maximale du panneau (classes max-w-* de Tailwind).
  maxWidth: {
    type: String,
    default: 'lg', // md | lg | 2xl | 4xl
  },
  // Classes additionnelles du panneau (ex. 'max-h-[85vh] flex flex-col').
  panelClass: {
    type: [String, Array, Object],
    default: '',
  },
  // Titre : rend l'en-tête standard (h3 + bordure) et câble aria-labelledby.
  title: {
    type: String,
    default: undefined,
  },
  // Id d'un titre custom (aria-labelledby) quand on ne passe pas `title`.
  labelledby: {
    type: String,
    default: undefined,
  },
});

const emit = defineEmits(['close']);

const titleId = `base-modal-title-${++titleUid}`;

const maxWidthClass = computed(() => ({
  md: 'max-w-md',
  lg: 'max-w-lg',
  '2xl': 'max-w-2xl',
  '4xl': 'max-w-4xl',
}[props.maxWidth] || 'max-w-lg'));

const panel = ref(null);
let previouslyFocused = null;

const focusables = () =>
  Array.from(
    panel.value?.querySelectorAll(
      'button, [href], input, select, textarea, [tabindex]:not([tabindex="-1"])'
    ) || []
  ).filter((el) => !el.disabled && el.offsetParent !== null);

const handleKeydown = (event) => {
  if (event.key === 'Escape') {
    if (isTopOverlay(handleKeydown)) {
      emit('close');
    }
    return;
  }
  // Cycle de tabulation confiné au panneau.
  if (event.key === 'Tab') {
    const items = focusables();
    if (items.length === 0) return;
    const first = items[0];
    const last = items[items.length - 1];
    // Focus parti hors du panneau (clic sur une zone non focusable) :
    // on le ramène dedans au lieu de laisser Tab s'échapper vers la page.
    if (!panel.value?.contains(document.activeElement)) {
      event.preventDefault();
      (event.shiftKey ? last : first).focus();
    } else if (event.shiftKey && document.activeElement === first) {
      event.preventDefault();
      last.focus();
    } else if (!event.shiftKey && document.activeElement === last) {
      event.preventDefault();
      first.focus();
    }
  }
};

onMounted(() => {
  previouslyFocused = document.activeElement;
  pushOverlay(handleKeydown);
  document.addEventListener('keydown', handleKeydown);
  nextTick(() => {
    // Priorité à un éventuel [autofocus], sinon premier élément focusable (pas
    // la croix). Au doigt, on n'ouvre pas le clavier sur un formulaire que
    // l'on n'a pas encore lu : le focus va à la fenêtre elle-même.
    const touch = window.matchMedia?.('(pointer: coarse)').matches;
    const target = panel.value?.querySelector('[autofocus]')
      || (touch ? panel.value : focusables().find((el) => !('modalClose' in el.dataset)) || focusables()[0]);
    target?.focus({ preventScroll: true });
  });
});

onBeforeUnmount(() => {
  document.removeEventListener('keydown', handleKeydown);
  popOverlay(handleKeydown);
  previouslyFocused?.focus?.();
});
</script>
