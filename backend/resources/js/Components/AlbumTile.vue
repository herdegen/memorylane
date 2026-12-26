<template>
  <Link
    :href="`/albums/${album.id}`"
    class="group block min-w-0 focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-brand-600"
    @mouseenter="hovering = true"
    @mouseleave="hovering = false"
  >
    <!-- Photo seule : le titre est dessous, jamais par-dessus -->
    <PhotoPrint small :date="printDate" class="transition duration-200 group-hover:-translate-y-0.5" image-class="relative aspect-[3/2] sm:aspect-[4/3] bg-surface-100">
      <!-- Couverture vivante : les photos défilent en fondu (survol sur
           ordinateur, carte au centre de l'écran sur téléphone). Seule la
           première est chargée tant que la carte n'a pas été animée. -->
      <template v-if="frames.length">
        <img
          v-for="(src, k) in loadedFrames"
          :key="src"
          :src="src"
          alt=""
          class="absolute inset-0 w-full h-full object-cover transition-[opacity,transform] ease-out"
          :class="k === index ? 'opacity-100' : 'opacity-0'"
          :style="{ objectPosition: focusOf(k), transitionDuration: k === index && animating ? '700ms, 2600ms' : '700ms, 300ms', transform: k === index && animating ? 'scale(1.08)' : 'scale(1)' }"
          loading="lazy"
          decoding="async"
        />
      </template>
      <img
        v-else-if="album.cover_url"
        :src="album.cover_url"
        alt=""
        class="absolute inset-0 w-full h-full object-cover"
        loading="lazy"
        decoding="async"
      />
      <div v-else class="absolute inset-0 flex items-center justify-center bg-linear-to-br from-brand-50 to-surface-200">
        <svg class="h-12 w-12 text-brand-300" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z" />
        </svg>
      </div>

      <!-- Ajouté par d'autres depuis ma dernière visite -->
      <span v-if="album.new_count" class="absolute top-2 left-2 px-2 py-0.5 rounded-chip bg-brand-400 text-ink text-[13px] font-bold">{{ $tc(':count nouvelle photo|:count nouvelles photos', album.new_count) }}</span>
    </PhotoPrint>

    <h3 class="mt-3 px-0.5 font-display text-base sm:text-[17px] font-semibold leading-snug text-surface-900 line-clamp-3 sm:line-clamp-2">
      {{ album.name }}
    </h3>
  </Link>
</template>

<script setup>
import { computed, ref, watch, onBeforeUnmount } from 'vue';
import { Link } from '@inertiajs/vue3';
import PhotoPrint from '@/Components/PhotoPrint.vue';

const props = defineProps({
  album: { type: Object, required: true },
  // Téléphone : la carte au centre de l'écran s'anime (choisie par la page).
  live: { type: Boolean, default: false },
});

// ---- Couverture vivante ------------------------------------------------------
const frames = computed(() => (props.album.previews || []).map((p) => p.small));
const focusOf = (k) => props.album.previews?.[k]?.focus || undefined;
const index = ref(0);
const hovering = ref(false);
const activated = ref(false);
const reducedMotion = typeof window !== 'undefined' && window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
const animating = computed(() => !reducedMotion && frames.value.length > 1 && (hovering.value || props.live));
const loadedFrames = computed(() => (activated.value ? frames.value : frames.value.slice(0, 1)));
let timer = null;
const stop = () => { clearInterval(timer); timer = null; };
watch(animating, (on) => {
  stop();
  if (!on) return;
  activated.value = true;
  timer = setInterval(() => { index.value = (index.value + 1) % frames.value.length; }, 1600);
});
onBeforeUnmount(stop);

// Bord de l'époque ; un album qui traverse les décennies n'en a pas.
const printDate = computed(() => {
  const { first_at: a, last_at: b } = props.album;
  return a && b && Number(b.slice(0, 4)) - Number(a.slice(0, 4)) > 25 ? null : a;
});
</script>
