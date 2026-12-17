<template>
  <!-- Photo entière cadrée sur un visage (bounding_box en % de l'image),
       dans un conteneur CARRÉ : le navigateur agrandit et décale l'image. -->
  <span class="relative block aspect-square overflow-hidden bg-surface-100">
    <img
      :src="face.url"
      :alt="alt"
      class="absolute max-w-none transition-opacity duration-300"
      :class="ratio ? 'opacity-100' : 'opacity-0'"
      :style="style"
      loading="lazy"
      decoding="async"
      @load="onLoad"
    />
  </span>
</template>

<script setup>
import { computed, ref } from 'vue';

const props = defineProps({
  // { url, box: {x, y, width, height} en %, aspect: hauteur/largeur ou null }
  face: { type: Object, required: true },
  alt: { type: String, default: '' },
  // Part du cadre occupée par le visage (le reste : cheveux, épaules).
  fill: { type: Number, default: 0.45 },
});

// Proportions réelles une fois l'image chargée (l'orientation EXIF peut
// contredire largeur/hauteur enregistrées).
const natural = ref(null);
const ratio = computed(() => natural.value ?? props.face.aspect ?? null);
const onLoad = (e) => {
  const img = e.target;
  if (img.naturalWidth) natural.value = img.naturalHeight / img.naturalWidth;
};

const style = computed(() => {
  const r = ratio.value;
  const b = props.face.box;
  if (!r || !b) return { width: '100%', height: '100%', left: 0, top: 0, objectFit: 'cover' };

  // Unités : largeur du cadre = 1 ; l'image affichée mesure s × (s·r).
  const faceW = b.width / 100;
  const faceH = (b.height / 100) * r;
  const s = Math.max(props.fill / Math.max(faceW, faceH, 0.01), 1, 1 / r);
  const cx = (b.x + b.width / 2) / 100;
  const cy = ((b.y + b.height / 2) / 100) * r;
  // Visage centré, sans jamais laisser de vide sur un bord.
  const left = Math.min(0, Math.max(1 - s, 0.5 - s * cx));
  const top = Math.min(0, Math.max(1 - s * r, 0.5 - s * cy));

  return { width: `${s * 100}%`, left: `${left * 100}%`, top: `${top * 100}%` };
});
</script>
