<template>
  <div>
    <p
      ref="textEl"
      :class="[textClass, expanded ? '' : clampClass]"
    ><slot>{{ text }}</slot></p>
    <button
      v-if="overflowing || expanded"
      type="button"
      class="mt-0.5 font-semibold text-brand-700 dark:text-brand-300 hover:underline"
      :class="buttonClass"
      :aria-expanded="expanded"
      @click.stop="toggle"
    >
      {{ expanded ? $t('Voir moins') : $t('Voir plus') }}
    </button>
  </div>
</template>

<script setup>
import { ref, watch, nextTick, onMounted, onBeforeUnmount } from 'vue';

/**
 * Texte long coupé à quelques lignes, avec « Voir plus » / « Voir moins ».
 * Le bouton n'apparaît que si le texte dépasse VRAIMENT (mesuré, et remesuré
 * quand la largeur change : rotation du téléphone, fenêtre redimensionnée).
 *
 * Contenu mis en forme (liens…) : dans le slot, `text` restant le texte mesuré.
 *
 *   <ClampedText :text="moment.description" clamp-class="line-clamp-3" text-class="text-sm" />
 */
const props = defineProps({
  text: { type: String, default: '' },
  // Classes de coupe (Tailwind), retirées quand le texte est déplié.
  clampClass: { type: String, default: 'line-clamp-3' },
  // Classes du paragraphe (taille, couleur, whitespace-pre-line…).
  textClass: { type: [String, Array, Object], default: '' },
  buttonClass: { type: [String, Array, Object], default: 'text-xs' },
});
const emit = defineEmits(['toggle']);

const textEl = ref(null);
const expanded = ref(false);
const overflowing = ref(false);

const measure = () => {
  const el = textEl.value;
  if (!el || expanded.value) return;
  overflowing.value = el.scrollHeight > el.clientHeight + 1;
};

const toggle = () => {
  expanded.value = !expanded.value;
  emit('toggle', expanded.value);
  if (!expanded.value) nextTick(measure);
};

let observer = null;
onMounted(() => {
  measure();
  if (typeof ResizeObserver !== 'undefined' && textEl.value) {
    observer = new ResizeObserver(() => measure());
    observer.observe(textEl.value);
  }
});
onBeforeUnmount(() => observer?.disconnect());

// Autre texte (traduction, chapitre suivant du récit) : replié et remesuré.
watch(() => props.text, () => {
  expanded.value = false;
  nextTick(measure);
});
</script>
