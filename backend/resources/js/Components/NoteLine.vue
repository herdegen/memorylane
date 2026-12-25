<template>
  <span><template v-for="(part, i) in parts" :key="i"><template v-if="part.text">{{ part.text }}</template><template v-else>&nbsp;<a
    :href="part.href"
    target="_blank"
    rel="noopener noreferrer"
    class="whitespace-nowrap font-medium text-brand-700 dark:text-brand-300 underline underline-offset-2"
  >{{ part.label }}&nbsp;↗</a></template></template></span>
</template>

<script setup>
import { computed } from 'vue';
import { linkParts } from '@/utils/personNotes';

// Une ligne de notes, les adresses web réduites à un lien court.
const props = defineProps({ line: { type: String, required: true } });
const parts = computed(() => linkParts(props.line));
</script>
