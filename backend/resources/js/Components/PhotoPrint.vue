<template>
  <!-- Une photo dans le tirage de son époque (cf. utils/printEra). Sans `src`,
       le contenu vient du slot (couverture qui défile…). -->
  <span class="print" :class="[`print--${era}`, { 'print--sm': small, 'print--corners': corners && era !== 'plain' && era !== 'round' }]">
    <span class="print-sheet">
      <span class="print-image" :class="imageClass">
        <slot>
          <img
            :src="src"
            :alt="alt"
            :class="imgClass"
            :loading="eager ? 'eager' : 'lazy'"
            :fetchpriority="eager ? 'high' : 'auto'"
            decoding="async"
            @load="onLoad"
          />
        </slot>
      </span>
      <span v-if="era === 'border' && year" class="print-year" aria-hidden="true">{{ year }}</span>
    </span>
    <slot name="over" />
  </span>
</template>

<script setup>
import { computed, ref } from 'vue';
import { hasOwnBorder, printEra } from '@/utils/printEra';

const props = defineProps({
  src: { type: String, default: null },
  alt: { type: String, default: '' },
  // Date ou année de la photo : elle décide du bord.
  date: { type: [String, Number], default: null },
  corners: { type: Boolean, default: false },
  small: { type: Boolean, default: false },
  eager: { type: Boolean, default: false },
  imgClass: { type: [String, Array, Object], default: 'w-full h-full object-cover' },
  imageClass: { type: [String, Array, Object], default: '' },
});

const alreadyFramed = ref(false);
const onLoad = (e) => { alreadyFramed.value = printEra(props.date) !== 'plain' && hasOwnBorder(e.target); };
const era = computed(() => (alreadyFramed.value ? 'plain' : printEra(props.date)));
const year = computed(() => String(props.date ?? '').slice(0, 4));
</script>
