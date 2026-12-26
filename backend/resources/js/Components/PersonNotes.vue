<template>
  <!-- Notes d'une fiche : l'essentiel, coupé à quelques lignes ; les sources
       et les vérifications dans leur propre fenêtre. -->
  <div>
    <ClampedText
      v-if="split.essential.length"
      :text="essentialText"
      clamp-class="line-clamp-3 sm:line-clamp-5"
      :text-class="['text-sm text-surface-600 whitespace-pre-line break-words', { 'text-left': unfolded }]"
      button-class="text-sm max-sm:min-h-10 px-2 sm:px-0"
      @toggle="unfolded = $event"
    ><template v-for="(line, i) in split.essential" :key="i"><template v-if="i">{{ '\n' }}</template><NoteLine :line="tr.lines(line)" /></template></ClampedText>
    <div class="flex flex-wrap items-center justify-center sm:justify-start gap-x-3 gap-y-1.5" :class="{ 'mt-1.5': split.essential.length }">
      <TranslateButton v-if="split.essential.length" :tr="tr" class="justify-center sm:justify-start" />
      <button
        v-if="researchCount"
        type="button"
        class="inline-flex items-center gap-1.5 max-sm:min-h-10 text-sm font-medium text-surface-500 hover:text-brand-700 underline decoration-surface-300 underline-offset-4"
        aria-haspopup="dialog"
        @click="open = true"
      >{{ $t('Sources et recherches (:count)', { count: researchCount }) }}</button>
    </div>

    <BaseModal v-if="open" :title="$t('Sources et recherches')" max-width="2xl" @close="open = false">
      <div class="px-5 sm:px-6 py-5 space-y-6 text-sm text-surface-700 break-words">
        <TranslateButton :tr="tr" />
        <section v-for="group in groups" :key="group.title">
          <h4 class="text-xs font-semibold uppercase tracking-widest text-surface-500">{{ group.title }}</h4>
          <ul class="mt-2 divide-y divide-surface-200">
            <li v-for="(line, i) in group.lines" :key="i" class="py-2.5"><NoteLine :line="tr.lines(line).replace(/\s*:$/, '')" /></li>
          </ul>
        </section>
      </div>
    </BaseModal>
  </div>
</template>

<script setup>
import { computed, ref } from 'vue';
import BaseModal from '@/Components/BaseModal.vue';
import ClampedText from '@/Components/ClampedText.vue';
import NoteLine from '@/Components/NoteLine.vue';
import TranslateButton from '@/Components/TranslateButton.vue';
import { splitNotes } from '@/utils/personNotes';
import { t } from '@/i18n';

const props = defineProps({
  notes: { type: String, required: true },
  // Résultat de useContentTranslation() : la traduction se fait ligne à ligne.
  tr: { type: Object, required: true },
});

const open = ref(false);
// Déplié : aligné à gauche (un long texte centré se lit mal).
const unfolded = ref(false);
const split = computed(() => splitNotes(props.notes));
const essentialText = computed(() => split.value.essential.map((l) => props.tr.lines(l)).join('\n'));
const researchCount = computed(() => split.value.remarks.length + split.value.sources.length);
const groups = computed(() => [
  { title: t('Variantes et vérifications'), lines: split.value.remarks },
  { title: t('Sources'), lines: split.value.sources },
].filter((g) => g.lines.length));
</script>
