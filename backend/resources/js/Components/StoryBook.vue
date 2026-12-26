<template>
  <!-- Une histoire = un livre posé sur la page. L'image (jamais recadrée) est
       collée sur la toile de la couverture ; sans image, le titre seul. Le
       livre s'entrouvre au survol et s'ouvre quand on le choisit. -->
  <Link
    :href="`/stories/${story.id}`"
    class="book"
    :class="[`book--${size}`, { 'book--open': opening }]"
    :style="{ '--cloth': cloth }"
    :aria-label="story.title"
    @click="open"
  >
    <span class="book-pages" aria-hidden="true"></span>
    <span class="book-cover">
      <span v-if="image" class="book-plate"><img :src="image" alt="" loading="lazy" decoding="async" /></span>
      <span class="book-title" :class="{ 'book-title--alone': !image }">{{ story.title }}</span>
      <span v-if="story.years" class="book-years">{{ story.years[0] }} – {{ story.years[1] }}</span>
    </span>
  </Link>
</template>

<script setup>
import { computed, ref } from 'vue';
import { Link, router } from '@inertiajs/vue3';

const props = defineProps({
  // { id, title, years: [a, b] | null, cover: url | { url } | null }
  story: { type: Object, required: true },
  cloth: { type: String, default: '#3b4048' },
  size: { type: String, default: 'md' }, // md | lg
});

const image = computed(() => (typeof props.story.cover === 'string' ? props.story.cover : props.story.cover?.url) || null);

// On voit la couverture tourner avant d'arriver sur la page.
const opening = ref(false);
const open = (e) => {
  if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
  if (window.matchMedia?.('(prefers-reduced-motion: reduce)').matches) return;
  e.preventDefault();
  if (opening.value) return;
  opening.value = true;
  setTimeout(() => router.visit(`/stories/${props.story.id}`), 420);
};
</script>

<style>
.book { position: relative; display: block; width: 100%; aspect-ratio: 5 / 7; perspective: 1400px; border-radius: 2px 5px 5px 2px; }
.book:focus-visible { outline: 2px solid var(--color-brand-500); outline-offset: 6px; }
/* Tranche : les pages dépassent un peu à droite et en bas */
.book-pages {
  position: absolute; inset: 6px 0 5px 5px; border-radius: 1px 3px 3px 1px;
  background: repeating-linear-gradient(90deg, #efeadd 0 2px, #d9d2c1 2px 3px); box-shadow: 0 6px 16px rgb(0 0 0 / .28);
}
.book-cover {
  position: absolute; inset: 0 6px 0 0; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 5%;
  padding: 9% 9% 9% 14%; text-align: center; color: #f3ead6; border-radius: 2px 5px 5px 2px;
  background: linear-gradient(90deg, rgb(0 0 0 / .34) 0, rgb(0 0 0 / .08) 5%, rgb(255 255 255 / .1) 6.5%, transparent 9%), var(--cloth);
  transform-origin: 0 50%; transition: transform .45s cubic-bezier(.3, .6, .3, 1); backface-visibility: hidden;
}
@media (hover: hover) { .book:hover .book-cover { transform: rotateY(-22deg); } }
.book--open .book-cover, .book--open:hover .book-cover { transform: rotateY(-105deg); }
.book-plate { flex: 0 1 auto; min-height: 0; display: flex; max-width: 100%; }
.book-plate img { display: block; max-width: 100%; max-height: 100%; width: auto; height: auto; object-fit: contain; box-shadow: 0 0 0 1px rgb(0 0 0 / .35); }
.book-title { flex: none; font-family: var(--font-display); font-weight: 600; font-size: 16px; line-height: 1.22; text-wrap: balance; display: -webkit-box; -webkit-box-orient: vertical; -webkit-line-clamp: 4; overflow: hidden; }
.book-title--alone { font-size: 21px; -webkit-line-clamp: 6; padding-block: 12%; border-block: 1px solid rgb(243 234 214 / .55); }
.book-years { flex: none; font-size: 13px; opacity: .85; }
.book--lg .book-title { font-size: 21px; }
.book--lg .book-title--alone { font-size: 28px; }
@media (prefers-reduced-motion: reduce) { .book-cover { transition: none; } .book:hover .book-cover { transform: none; } }
</style>
