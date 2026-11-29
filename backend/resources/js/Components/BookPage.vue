<template>
  <!-- Une page de l'album-livre dans son emplacement (moitié gauche, moitié
       droite, ou page seule) : la page garde ses proportions, collée au dos
       du livre ; ses photos sont des zones qui ouvrent la visionneuse. -->
  <div class="slot" :class="`slot-${side}`">
    <div v-if="page" class="page relative" :class="`page-${side}`" :style="{ aspectRatio: `${page.width} / ${page.height}`, width: `min(100cqw, ${page.width / page.height} * 100cqh)` }">
      <img :src="page.image" :alt="page.title || $t('Page :n', { n: page.position })" class="absolute inset-0 w-full h-full object-contain" draggable="false" />
      <template v-if="interactive">
        <button
          v-for="h in page.hotspots"
          :key="h.media_id"
          type="button"
          class="hotspot absolute"
          :style="{ left: `${h.x}%`, top: `${h.y}%`, width: `${h.w}%`, height: `${h.h}%` }"
          :aria-label="titleOf(h.media_id) || $t('Ouvrir la photo')"
          :title="titleOf(h.media_id) || undefined"
          @click="$emit('open', h.media_id)"
        ></button>
      </template>
    </div>
  </div>
</template>

<script setup>
defineProps({
  page: { type: Object, default: null },
  side: { type: String, default: 'single' }, // left | right | single
  interactive: { type: Boolean, default: true },
  titleOf: { type: Function, default: () => null },
});
defineEmits(['open']);
</script>

<style scoped>
.slot { container-type: size; display: flex; align-items: center; justify-content: center; }
.slot-left { justify-content: flex-end; }
.slot-right { justify-content: flex-start; }
.page { background: #e8dcc4; box-shadow: 0 18px 40px rgba(0, 0, 0, 0.45); border-radius: 6px; }
.page-left { border-radius: 6px 0 0 6px; box-shadow: -10px 18px 40px rgba(0, 0, 0, 0.45), inset -18px 0 24px -16px rgba(0, 0, 0, 0.35); }
.page-right { border-radius: 0 6px 6px 0; box-shadow: 10px 18px 40px rgba(0, 0, 0, 0.45), inset 18px 0 24px -16px rgba(0, 0, 0, 0.35); }
.hotspot {
  border-radius: 3px;
  outline: 2px solid transparent;
  transition: outline-color 0.15s, box-shadow 0.15s, background-color 0.15s;
  cursor: zoom-in;
}
.hotspot:hover, .hotspot:focus-visible {
  outline-color: rgba(245, 158, 11, 0.95);
  box-shadow: 0 0 0 4px rgba(245, 158, 11, 0.25);
  background-color: rgba(255, 255, 255, 0.06);
}
</style>
