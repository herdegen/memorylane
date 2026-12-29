<template>
  <!-- Une histoire = un livre. Sa couverture a un genre, comme en librairie :
       biographie (portrait plein cadre), récit ou voyage (photo teintée),
       livre d'art, polar, vieux cuir, gravure sur bois, blason, ou simple toile. Le livre s'entrouvre
       au survol et s'ouvre quand on le choisit. -->
  <component
    :is="preview ? 'span' : Link"
    :href="preview ? undefined : `/stories/${story.id}`"
    class="book"
    :class="[`book--${look}`, { 'book--open': opening, 'book--preview': preview, 'book--dark-text': c.text === 'dark', 'book--low': c.at === 'bottom' }]"
    :style="{ '--cloth': c.color || cloth }"
    :aria-label="preview ? undefined : story.title"
    @click="open"
  >
    <span class="book-pages" aria-hidden="true"></span>
    <span class="book-cover" :aria-hidden="preview ? undefined : 'true'">
      <!-- Toile : l'image entière, collée -->
      <template v-if="look === 'cloth'">
        <span v-if="image" class="book-plate"><img :src="image" alt="" loading="lazy" decoding="async" /></span>
        <span class="book-title" :class="{ 'book-title--alone': !image }">{{ story.title }}</span>
        <span v-if="story.years" class="book-years">{{ story.years[0] }} – {{ story.years[1] }}</span>
      </template>

      <!-- Vieux cuir : filets dorés, pas d'image -->
      <span v-else-if="look === 'leather'" class="book-tooling">
        <span class="book-title">{{ parts.main }}</span>
        <span class="book-ornament" aria-hidden="true"></span>
        <span class="book-years">{{ parts.sub || (story.years ? `${story.years[0]} – ${story.years[1]}` : '') }}</span>
      </span>

      <!-- Blason : la couverture est l'écu, son champ, sa fasce (le titre) et son meuble -->
      <template v-else-if="look === 'arms'">
        <span class="book-charge"><img v-if="image || c.art" :src="image || `/images/covers/${c.art}.svg`" alt="" loading="lazy" decoding="async" /></span>
        <!-- Un nom de lieu à traits d’union (Ham-sous-Varsberg) ne se coupe pas -->
        <span class="book-band"><span class="book-title"><template v-for="(w, i) in parts.main.split(' ')" :key="i">{{ i ? ' ' : '' }}<span class="whitespace-nowrap">{{ w }}</span></template></span></span>
        <span class="book-foot">
          <span v-if="parts.sub" class="book-sub">{{ parts.sub }}</span>
          <span v-if="story.author" class="book-author">{{ story.author }}</span>
        </span>
      </template>

      <template v-else>
        <span class="book-image">
          <img v-if="image" :src="image" alt="" loading="lazy" decoding="async" :style="framing" />
          <!-- Gravure sans photo : un village badois, ses vignes, son clocher -->
          <img v-else-if="look === 'print'" src="/images/covers/oberweier.svg" alt="" loading="lazy" decoding="async" />
          <!-- Polar sans photo : une rue la nuit -->
          <svg v-else-if="look === 'thriller'" viewBox="0 0 500 700" preserveAspectRatio="xMidYMax slice" aria-hidden="true">
            <defs>
              <linearGradient :id="`${uid}s`" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#2a0507" /><stop offset=".55" stop-color="#8d1512" /><stop offset=".75" stop-color="#d9421f" /></linearGradient>
              <radialGradient :id="`${uid}l`"><stop offset="0" stop-color="#ffe2a0" stop-opacity=".95" /><stop offset=".25" stop-color="#ffb45a" stop-opacity=".45" /><stop offset="1" stop-color="#ff7a2a" stop-opacity="0" /></radialGradient>
              <linearGradient :id="`${uid}g`" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#b8301a" /><stop offset="1" stop-color="#120304" /></linearGradient>
            </defs>
            <rect width="500" height="700" :fill="`url(#${uid}s)`" />
            <path d="M0 700V210l34-26v-52h16v40l58-44 14 12v70l40 30v52l34 24v60l22 14v112H282V404l24-16v-58l38-28v-66l46-38v-54h18v40l50-40 42 34v522z" fill="#0b0304" />
            <path d="M218 502h64l218 198H0z" :fill="`url(#${uid}g)`" />
            <g fill="#e0552a" opacity=".85"><path d="M60 250h22v34H60zM128 330h15v26h-15zM432 268h22v36h-22zM352 356h15v24h-15z" /></g>
            <circle cx="356" cy="372" r="150" :fill="`url(#${uid}l)`" />
            <path d="M352 372h8v226h-8zM343 352h26l-5 24h-16zM338 346h36l-18-16zM342 598h28v8h-28z" fill="#050102" />
            <path d="M243 648l-150 52h84l84-46z" fill="#050102" opacity=".75" />
            <path d="M233 540c0-12 5-20 5-20l-11-2 3-5 10-1 3-17h20l4 17 9 1 3 5-10 2s6 9 6 21c10 5 17 17 18 34l4 48h-9l2 32h-13l-3-38h-16l-4 38h-13l1-32h-10l3-49c1-17 6-29 14-34z" fill="#050102" />
          </svg>
        </span>
        <span class="book-shade" aria-hidden="true"></span>

        <template v-if="look === 'portrait'">
          <span class="book-text">
            <span v-if="story.author" class="book-author">{{ story.author }}</span>
            <span class="book-name"><small v-if="name.first">{{ name.first }}</small><b :style="{ fontSize: `${lastSize}cqw` }">{{ name.last }}</b></span>
          </span>
          <span v-if="parts.sub" class="book-sub">{{ parts.sub }}</span>
        </template>
        <template v-else>
          <span class="book-text">
            <span class="book-title">{{ parts.main }}</span>
            <span v-if="parts.sub" class="book-sub">{{ parts.sub }}</span>
          </span>
          <span v-if="story.author" class="book-author">{{ story.author }}</span>
        </template>
      </template>
    </span>
  </component>
</template>

<script setup>
import { computed, ref, useId } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import { splitName, splitTitle } from '@/utils/bookCover';

const props = defineProps({
  // { id, title, author, years: [a, b] | null, cover: { url, style, x, y, zoom, color, text } | null }
  story: { type: Object, required: true },
  cloth: { type: String, default: '#3b4048' },
  // Aperçu dans le formulaire : ni lien, ni animation.
  preview: { type: Boolean, default: false },
});

const uid = `bk${String(useId()).replace(/\W/g, '')}`;
const c = computed(() => props.story.cover || {});
const image = computed(() => c.value.url || null);
// Sans image, une couverture de photo n'a pas de sens : toile.
const look = computed(() => {
  const style = c.value.style || 'cloth';
  return !image.value && ['portrait', 'place', 'art'].includes(style) ? 'cloth' : style;
});
const framing = computed(() => {
  const at = `${c.value.x ?? 50}% ${c.value.y ?? 30}%`;
  return { objectPosition: at, transformOrigin: at, transform: `scale(${c.value.zoom || 1})` };
});
const parts = computed(() => splitTitle(props.story.title));
const name = computed(() => splitName(parts.value.main));
// Le nom remplit la largeur, quel que soit son nombre de lettres.
const lastSize = computed(() => Math.min(27, 142 / Math.max(4, name.value.last.length)));

// On voit la couverture tourner avant d'arriver sur la page.
const opening = ref(false);
const open = (e) => {
  if (props.preview || e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
  if (window.matchMedia?.('(prefers-reduced-motion: reduce)').matches) return;
  e.preventDefault();
  if (opening.value) return;
  opening.value = true;
  setTimeout(() => router.visit(`/stories/${props.story.id}`), 420);
};
</script>

<style>
.book { position: relative; display: block; width: 100%; aspect-ratio: 5 / 7.4; perspective: 1400px; border-radius: 2px 4px 4px 2px; container-type: inline-size; }
.book:focus-visible { outline: 2px solid var(--color-brand-500); outline-offset: 6px; }
/* Tranche : les pages dépassent un peu à droite et en bas */
.book-pages {
  position: absolute; inset: 1.5% 0 1% 3%; border-radius: 1px 3px 3px 1px;
  background: repeating-linear-gradient(90deg, #efeadd 0 2px, #d9d2c1 2px 3px); box-shadow: 0 6px 16px rgb(0 0 0 / .28);
}
.book-cover {
  position: absolute; inset: 0 2.6% 0 0; overflow: hidden; border-radius: 2px 4px 4px 2px; color: #f6f1e4; background: var(--cloth);
  transform-origin: 0 50%; transition: transform .45s cubic-bezier(.3, .6, .3, 1); backface-visibility: hidden;
}
/* Mors : le pli de la couverture, le long du dos */
.book-cover::after { content: ''; position: absolute; inset: 0; pointer-events: none; background: linear-gradient(90deg, rgb(0 0 0 / .3) 0, rgb(0 0 0 / .05) 3.5%, rgb(255 255 255 / .16) 4.6%, transparent 7%); }
@media (hover: hover) { .book:not(.book--preview):hover .book-cover { transform: rotateY(-22deg); } }
.book--open .book-cover, .book--open:hover .book-cover { transform: rotateY(-105deg) !important; }
@media (prefers-reduced-motion: reduce) { .book-cover { transition: none; } .book:hover .book-cover { transform: none !important; } }
.book-title, .book-name, .book-sub, .book-author { display: block; text-wrap: balance; }
.book-title, .book-name { font-family: var(--font-display); font-weight: 600; line-height: 1.12; }
.book-image, .book-shade { position: absolute; inset: 0; overflow: hidden; }
.book-image img, .book-image svg { display: block; width: 100%; height: 100%; object-fit: cover; }
.book-text { position: absolute; z-index: 1; left: 8.5%; right: 6%; }
.book-sub { font-size: 6cqw; line-height: 1.25; }
.book-author { font-size: 5.2cqw; letter-spacing: .02em; }

/* Toile */
.book--cloth .book-cover { display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 5%; padding: 8% 8% 8% 12%; text-align: center; }
.book-plate { flex: 0 1 auto; min-height: 0; display: flex; max-width: 100%; }
.book-plate img { display: block; max-width: 100%; max-height: 100%; width: auto; height: auto; object-fit: contain; box-shadow: 0 0 0 1px rgb(0 0 0 / .35); }
.book--cloth .book-title { flex: none; font-size: 8.6cqw; }
.book--cloth .book-title--alone { font-size: 11.5cqw; padding-block: 12%; border-block: 1px solid rgb(243 234 214 / .55); }
.book-years { flex: none; font-size: 6cqw; opacity: .85; }

/* Biographie : portrait noir et blanc plein cadre, nom en très grand */
.book--portrait .book-image img { filter: grayscale(1) contrast(1.06); }
.book--portrait .book-shade { background: linear-gradient(180deg, rgb(0 0 0 / .62) 0, rgb(0 0 0 / .3) 30%, transparent 46%, transparent 74%, rgb(0 0 0 / .6)); }
.book--portrait .book-text { top: 4.5%; right: 4%; }
.book--portrait .book-author { color: #dcc57a; font-weight: 600; font-size: 6cqw; margin-bottom: 3.5%; }
.book-name small { display: block; font-size: 9.5cqw; font-weight: 500; line-height: 1; }
.book-name b { display: block; font-weight: 600; line-height: .98; letter-spacing: -.025em; white-space: nowrap; }
.book--portrait .book-sub { position: absolute; z-index: 1; left: 8.5%; right: 8%; bottom: 4.5%; font-weight: 500; }
.book--portrait.book--dark-text .book-shade { background: linear-gradient(180deg, rgb(255 255 255 / .7), transparent 44%, transparent 74%, rgb(0 0 0 / .55)); }
.book--portrait.book--dark-text .book-name { color: #1d1838; }
.book--portrait.book--dark-text .book-author { color: #6d6620; }

/* Récit, voyage : photo teintée par la couleur du livre, titre centré en haut */
.book--place .book-cover { background: #f2dfb8; }
.book--place .book-image img { filter: grayscale(1) contrast(1.12) brightness(1.06); mix-blend-mode: multiply; }
.book--place .book-shade { background: linear-gradient(180deg, var(--cloth) 0, color-mix(in srgb, var(--cloth) 88%, transparent) 24%, color-mix(in srgb, var(--cloth) 18%, transparent) 46%, transparent 74%, color-mix(in srgb, var(--cloth) 85%, transparent)); }
.book--place .book-text { top: 6%; text-align: center; }
.book--place .book-title { font-size: 12.6cqw; }
.book--place .book-sub { margin-top: 3%; font-style: italic; font-family: var(--font-display); }
.book--place .book-author { position: absolute; z-index: 1; bottom: 4%; left: 8%; right: 6%; text-align: center; }
/* Titre en bas, quand le sujet est en haut de la photo */
.book--place.book--low .book-shade { background: linear-gradient(0deg, var(--cloth) 0, color-mix(in srgb, var(--cloth) 88%, transparent) 24%, color-mix(in srgb, var(--cloth) 18%, transparent) 46%, transparent 74%, color-mix(in srgb, var(--cloth) 60%, transparent)); }
.book--place.book--low .book-text { top: auto; bottom: 6%; }
.book--place.book--low .book-author { top: 4%; bottom: auto; }

/* Livre d'art : l'œuvre en couleurs, un cartel dessous */
.book--art .book-cover { background: #f4f2ec; color: #1b1c1d; }
.book--art .book-image { inset: 0 0 37% 0; }
.book--art .book-shade { display: none; }
.book--art .book-text { top: 66.5%; }
.book--art .book-title { font-size: 9.6cqw; line-height: 1.08; }
.book--art .book-sub { margin-top: 2.5%; font-size: 5.4cqw; color: #55575a; }
.book--art .book-author { display: none; }

/* Polar */
.book--thriller .book-cover { background: #0a0304; }
.book--thriller .book-image img { filter: grayscale(1) contrast(1.5) brightness(.8); }
.book--thriller .book-image:has(img)::after { content: ''; position: absolute; inset: 0; background: #c4201a; mix-blend-mode: multiply; }
.book--thriller .book-shade { background: linear-gradient(180deg, rgb(0 0 0 / .72) 0, rgb(0 0 0 / .25) 40%, transparent 60%, rgb(0 0 0 / .8)); }
.book--thriller .book-text { top: 5%; }
.book--thriller .book-title { font-family: Anton, Impact, sans-serif; font-weight: 400; text-transform: uppercase; font-size: 19cqw; line-height: 1.02; color: #fff; text-wrap: wrap; }
.book--thriller .book-sub { margin-top: 3%; font-weight: 600; color: #ffb27a; }
.book--thriller .book-author { position: absolute; z-index: 1; bottom: 4%; left: 8.5%; text-transform: uppercase; letter-spacing: .12em; font-size: 4.6cqw; }

/* Vieux cuir */
.book--leather .book-cover {
  color: #dcb968; text-shadow: 0 1px 0 rgb(0 0 0 / .5);
  background: radial-gradient(ellipse at 50% 45%, rgb(255 210 150 / .18), rgb(0 0 0 / .45)), var(--cloth);
}
.book-tooling { position: absolute; inset: 5% 5% 5% 9%; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 6%; padding: 9%; text-align: center; border: 1.5px solid currentColor; outline: 1px solid currentColor; outline-offset: -7px; }
.book--leather .book-title { font-size: 10.4cqw; }
.book-ornament { width: 22%; aspect-ratio: 1; flex: none; background: currentColor; clip-path: polygon(50% 0, 57% 43%, 100% 50%, 57% 57%, 50% 100%, 43% 57%, 0 50%, 43% 43%); }

/* Gravure sur bois, façon almanach : titre à l'encre dans le ciel */
.book--print .book-cover { background: #f0e4c8; color: #1c2a33; }
.book--print .book-image:has(img[style]) { inset: 34% 0 0; }
.book--print .book-image img[style] { filter: grayscale(1) contrast(1.35); mix-blend-mode: multiply; }
.book--print .book-shade { display: none; }
.book--print .book-text { top: 5.5%; text-align: center; }
.book--print .book-title { font-size: 11.6cqw; line-height: 1.06; }
.book--print .book-sub { margin-top: 2.5%; font-size: 7cqw; font-weight: 600; color: #a34022; }
.book--print .book-author { position: absolute; z-index: 1; bottom: 0; left: 0; right: 0; padding: 2.6% 6% 2.8% 9%; text-align: center; font-size: 5cqw; background: #1c2a33; color: #f0e4c8; }

/* Blason */
.book--arms .book-cover { background: linear-gradient(120deg, rgb(255 255 255 / .1), transparent 45%, rgb(0 0 0 / .16)), var(--cloth); }
.book-charge { position: absolute; inset: 7% 8% 53% 12%; display: flex; align-items: flex-end; justify-content: center; }
.book-charge img { width: 100%; max-height: 100%; object-fit: contain; object-position: 50% 100%; }
.book-band { position: absolute; inset: 48.5% 0 23%; display: flex; align-items: center; justify-content: center; padding: 0 6% 0 9%; text-align: center; background: #f5f1e6; color: #1b1213; box-shadow: 0 0 0 1px rgb(27 18 19 / .75); }
.book--arms .book-title { font-size: 8.4cqw; line-height: 1.12; }
.book-foot { position: absolute; left: 9%; right: 6%; top: 80%; bottom: 4%; display: flex; flex-direction: column; justify-content: space-between; text-align: center; }
.book--arms .book-sub { font-family: var(--font-display); font-size: 7cqw; }
</style>
