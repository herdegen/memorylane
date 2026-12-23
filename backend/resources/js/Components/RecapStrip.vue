<template>
  <!-- Récaps à la une (Accueil) : des tirages collés sur la page ; légende
       au crayon de couleur tant que le récap n'a pas été regardé. -->
  <section>
    <div class="flex items-baseline justify-between gap-3 mb-3">
      <h2 class="font-display text-xl sm:text-2xl font-semibold text-surface-900">{{ onPage ? $t('À la une') : $t('Récaps') }}</h2>
      <Link v-if="!onPage" href="/recaps" class="max-sm:min-h-10 inline-flex items-center text-sm font-semibold text-brand-700 dark:text-brand-400 hover:underline">{{ $t('Tous les récaps') }}</Link>
    </div>
    <div class="flex items-start gap-6 overflow-x-auto -mx-4 px-5 sm:mx-0 sm:px-1.5 pt-1.5 pb-1 [scrollbar-width:none]">
      <button
        v-for="(r, i) in list"
        :key="r.key"
        type="button"
        class="group shrink-0 w-28 text-left"
        @click="player?.play(r)"
      >
        <PhotoPrint small corners class="transition group-hover:-translate-y-1" :class="i % 2 ? 'rotate-1' : '-rotate-1'">
          <PersonAvatar :person="{ name: r.title, avatar_url: r.avatar_url, avatar_position: r.avatar_position }" shape="none" class="w-full aspect-[4/5]" />
        </PhotoPrint>
        <span class="mt-3 block text-sm font-semibold text-surface-900 leading-tight line-clamp-2">{{ r.title }}</span>
        <span class="block mt-0.5 text-[13px] leading-tight" :class="r.seen ? 'text-surface-500' : 'text-brand-700 font-medium'">{{ r.subtitle }}</span>
      </button>
    </div>
    <RecapPlayer ref="player" @seen="markSeen" />
  </section>
</template>

<script setup>
import { ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import PhotoPrint from '@/Components/PhotoPrint.vue';
import PersonAvatar from '@/Components/PersonAvatar.vue';
import RecapPlayer from '@/Components/RecapPlayer.vue';

const props = defineProps({
  recaps: { type: Array, default: () => [] },
  // Sur la page Récaps elle-même : ni titre répété, ni lien vers cette page.
  onPage: { type: Boolean, default: false },
});
const player = ref(null);
const list = ref(props.recaps.map((r) => ({ ...r })));
const emit = defineEmits(['seen']);
const markSeen = (key) => {
  emit('seen', key);
  list.value = list.value.map((r) => (r.key === key ? { ...r, seen: true, new: 0 } : r));
};
</script>
