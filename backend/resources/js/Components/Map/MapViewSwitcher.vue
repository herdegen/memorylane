<template>
  <!-- Une carte, plusieurs vues : une seule à la fois (ce ne sont pas des
       couches à cocher). -->
  <div
    role="radiogroup"
    :aria-label="$t('Vue de la carte')"
    class="grid gap-0.5 p-1 rounded-2xl"
    :class="views.length > 2 ? 'grid-cols-4' : 'grid-cols-2'"
  >
    <button
      v-for="v in views"
      :key="v.key"
      type="button"
      role="radio"
      :aria-checked="modelValue === v.key"
      :title="v.title"
      class="h-[50px] min-w-0 rounded-xl flex flex-col items-center justify-center gap-0.5 text-xs font-bold transition-colors
             focus:outline-hidden focus-visible:ring-2 focus-visible:ring-brand-500"
      :class="modelValue === v.key ? 'bg-brand-700 text-snow' : 'text-surface-700 hover:bg-surface-100'"
      @click="$emit('update:modelValue', v.key)"
    >
      <svg class="w-[18px] h-[18px]" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24" aria-hidden="true"><path :d="v.icon" /></svg>
      <span class="truncate max-w-full px-0.5">{{ v.label }}</span>
    </button>
  </div>
</template>

<script setup>
import { computed } from 'vue';
import { t } from '@/i18n';

const props = defineProps({
  modelValue: { type: String, required: true },
  friends: { type: Boolean, default: false },
});
defineEmits(['update:modelValue']);

const ICONS = {
  albums: 'M5 6h14a2 2 0 012 2v10a2 2 0 01-2 2H5a2 2 0 01-2-2V8a2 2 0 012-2zM7 3h10',
  home: 'M3 11l9-7 9 7v9a1 1 0 01-1 1H4a1 1 0 01-1-1zM10 21v-6h4v6',
  time: 'M6 3h12M6 21h12M7 3c0 5 10 5 10 9s-10 4-10 9M17 3c0 5-10 5-10 9s10 4 10 9',
  origins: 'M12 21a2 2 0 100-4 2 2 0 000 4zM6 7a2 2 0 100-4 2 2 0 000 4zM18 7a2 2 0 100-4 2 2 0 000 4zM12 17v-4M6 7v3a3 3 0 003 3h6a3 3 0 003-3V7',
};

// Cercle d'amis : ni frise de la famille, ni origines.
const views = computed(() => [
  { key: 'albums', label: t('Albums'), title: t('Les albums, là où ils ont été pris'), icon: ICONS.albums },
  { key: 'home', label: t('Où on vit'), title: props.friends ? t('Où vivent mes amis') : t('Où vit la famille'), icon: ICONS.home },
  ...(props.friends ? [] : [
    { key: 'time', label: t('Le temps'), title: t('La famille dans le temps'), icon: ICONS.time },
    { key: 'origins', label: t('Origines'), title: t('Mes origines'), icon: ICONS.origins },
  ]),
]);
</script>
