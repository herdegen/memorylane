<template>
  <!-- Téléphone et tablette (< 1280 px) : segmenté en tête de l'onglet « Proches » (« Amis » en mode
       amis) — Personnes · Arbre (Réseau) · Carte. Les pages Arbre, Réseau et
       Carte sont pleine hauteur : voir `.app-viewport` dans app.css. -->
  <div class="xl:hidden h-13 px-4 py-2 bg-page">
    <div class="grid h-10 border-b border-surface-300 sm:max-w-md sm:mx-auto" role="tablist" :class="segments.length > 2 ? 'grid-cols-3' : 'grid-cols-2'">
      <Link
        v-for="s in segments"
        :key="s.href"
        :href="s.href"
        role="tab"
        :aria-selected="s.active"
        class="flex items-center justify-center -mb-px border-b-2 text-[15px] font-semibold transition"
        :class="s.active ? 'border-brand-500 text-surface-900' : 'border-transparent text-surface-500'"
      >
        {{ s.label }}
      </Link>
    </div>
  </div>
</template>

<script setup>
import { computed } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import { useCircle } from '@/Composables/useCircle';
import { t } from '@/i18n';

const page = usePage();
const { isFriends, peopleLabel } = useCircle();

const segments = computed(() => {
  const c = page.component;
  return [
    { href: '/people', label: peopleLabel.value, active: c.startsWith('People/') },
    isFriends.value
      ? { href: '/network', label: t('Réseau'), active: c.startsWith('Network/') }
      : { href: '/family-tree', label: t('Arbre'), active: c.startsWith('FamilyTree/') || c.startsWith('Network/') },
    // Amis : la carte a son propre onglet.
    ...(isFriends.value ? [] : [{ href: '/map', label: t('Carte'), active: c.startsWith('Map/') }]),
  ];
});
</script>
