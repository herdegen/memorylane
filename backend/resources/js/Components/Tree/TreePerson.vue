<template>
  <!-- Une personne de l'arbre (téléphone) : portrait, prénom, et qui elle est pour vous. -->
  <button
    type="button"
    class="tree-person min-w-0 flex flex-col items-center gap-0.5 rounded-xl px-1 py-1 text-center active:bg-surface-100"
    @click="$emit('pick', person)"
  >
    <PersonAvatar
      :person="person"
      alt=""
      shape="rounded"
      :class="small ? 'w-12 h-14' : 'w-18 h-20'"
      :img-class="person.deceased ? 'grayscale-[.6]' : ''"
      fallback-class="bg-surface-100 text-surface-400 font-display font-semibold text-2xl"
    />
    <span class="w-full leading-tight" :class="small ? 'text-[13px] font-semibold truncate' : 'text-[15px] font-bold line-clamp-2'">
      {{ small ? person.first_name : fullName }}
    </span>
    <!-- Grands-parents : leur place au-dessus de leur enfant dit déjà qui ils sont. -->
    <span v-if="person.relation && !small" class="w-full text-xs leading-tight text-brand-700 dark:text-brand-300 line-clamp-2">{{ person.relation }}</span>
    <span v-if="note || (!small && person.life)" class="w-full text-[13px] leading-tight text-surface-500">{{ note || person.life }}</span>
  </button>
</template>

<script setup>
import { computed } from 'vue';
import PersonAvatar from '@/Components/PersonAvatar.vue';

const props = defineProps({
  person: { type: Object, required: true },
  small: { type: Boolean, default: false },
  note: { type: String, default: null },
});
defineEmits(['pick']);
const fullName = computed(() => [props.person.first_name, props.person.last_name].filter(Boolean).join(' ') || props.person.name);
</script>
