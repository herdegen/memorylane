<template>
  <!-- Barre d'onglets (téléphone) : Accueil · Histoires · ⊕ · Albums · Proches.
       Arbre, Réseau et Carte vivent dans « Proches » (segmenté) ; en mode
       amis l'onglet s'appelle « Amis ». -->
  <nav
    class="sm:hidden fixed inset-x-0 bottom-0 z-40 bg-white border-t border-surface-200
           grid grid-cols-5 pb-[env(safe-area-inset-bottom)]"
    :aria-label="$t('Navigation principale')"
    data-tour="tabbar"
  >
    <Link href="/dashboard" :class="tabClass('home')" :aria-current="isActive('home') ? 'page' : undefined">
      <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path d="M3 11l9-7 9 7v9a1 1 0 01-1 1h-5v-6h-6v6H4a1 1 0 01-1-1z" /></svg>
      <span>{{ $t('Accueil') }}</span>
    </Link>
    <!-- Famille : les histoires ; amis (pas d'histoires) : la carte. -->
    <Link v-if="isFriends" href="/map" :class="tabClass('map')" :aria-current="isActive('map') ? 'page' : undefined">
      <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 21s7-6.3 7-11.5a7 7 0 10-14 0C5 14.7 12 21 12 21z" /><circle cx="12" cy="9.5" r="2.5" /></svg>
      <span>{{ $t('Carte') }}</span>
    </Link>
    <Link v-else href="/stories" :class="tabClass('stories')" :aria-current="isActive('stories') ? 'page' : undefined">
      <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 6.5C10.5 5 8 4.5 3.5 4.5v13c4.5 0 7 .5 8.5 2 1.5-1.5 4-2 8.5-2v-13c-4.5 0-7 .5-8.5 2zM12 6.5v13" /></svg>
      <span>{{ $t('Histoires') }}</span>
    </Link>
    <button type="button" class="flex items-center justify-center" :aria-label="$t('Ajouter des photos')" data-tour="add" @click="$emit('add')">
      <span class="w-14 h-14 -mt-6 rounded-full bg-brand-600 text-white flex items-center justify-center shadow-[0_10px_24px_-8px_rgba(217,119,6,.7)] dark:shadow-none">
        <svg class="w-7 h-7" fill="none" stroke="currentColor" stroke-width="2.4" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14" /></svg>
      </span>
    </button>
    <Link href="/albums" :class="tabClass('albums')" :aria-current="isActive('albums') ? 'page' : undefined">
      <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="6" width="18" height="14" rx="2" /><path d="M7 3h10" /></svg>
      <span>{{ $t('Albums') }}</span>
    </Link>
    <Link href="/people" :class="tabClass('people')" :aria-current="isActive('people') ? 'page' : undefined">
      <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><circle cx="9" cy="8" r="3.5" /><circle cx="17" cy="10" r="2.5" /><path d="M3 19a6 6 0 0112 0M15 19a4 4 0 016 0" /></svg>
      <span>{{ isFriends ? $t('Amis') : $t('Proches') }}</span>
    </Link>
  </nav>
</template>

<script setup>
import { Link } from '@inertiajs/vue3';
import { useCircle } from '@/Composables/useCircle';
import { useNavTab } from '@/Composables/useNavTab';

defineEmits(['add']);

const { isActive } = useNavTab();
const { isFriends } = useCircle();

const TAB = 'flex flex-col items-center justify-center gap-0.5 h-16 text-[11px]';
const tabClass = (tab) => [TAB, isActive(tab) ? 'text-brand-700 font-bold' : 'text-surface-500 font-semibold'];
</script>
