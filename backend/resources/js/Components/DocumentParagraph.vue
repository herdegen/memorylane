<template>
  <div class="doc-para-wrap">
    <!-- Correction en cours -->
    <div v-if="editing" class="mb-4">
      <textarea
        ref="area"
        :value="draft"
        rows="6"
        class="doc-edit"
        :aria-label="$t('Corriger ce passage')"
        @input="$emit('update:draft', $event.target.value)"
        @keydown.esc.prevent="$emit('cancel')"
        @keydown.ctrl.enter.prevent="save"
        @keydown.meta.enter.prevent="save"
      />
      <div class="mt-2 flex flex-wrap items-center gap-2 text-xs text-surface-500">
        <button type="button" class="doc-mini doc-mini--primary" :disabled="busy || !draft.trim() || draft.trim() === text.trim()" @click="save">{{ $t('Enregistrer') }}</button>
        <button type="button" class="doc-mini" @click="$emit('cancel')">{{ $t('Annuler') }}</button>
        <span>{{ $t('Votre correction est visible de tous ; l’ancienne version reste dans l’historique.') }}</span>
      </div>
    </div>

    <!-- Lecture -->
    <div
      v-else
      class="doc-para"
      :class="{ 'is-flagged': openNotes.length, 'is-footnote': footnote, 'is-tappable': canTap }"
      :data-para="paragraph.i"
      @click="onTap"
    >
      <span v-if="canEdit || versions.length" class="doc-acts" @click.stop>
        <button v-if="canEdit" type="button" :title="$t('Corriger ce passage')" :aria-label="$t('Corriger ce passage')" @click="$emit('edit', paragraph.i)">✎</button>
        <button v-if="canEdit" type="button" :title="$t('Signaler un doute ou une incohérence')" :aria-label="$t('Signaler un doute ou une incohérence')" @click="$emit('flag', paragraph.i)">⚑</button>
        <button v-if="versions.length" type="button" :title="$t('Versions de ce passage')" :aria-label="$t('Versions de ce passage')" @click="$emit('toggle-versions', paragraph.i)">🕘</button>
      </span>
      <p class="doc-para-text" v-html="html" />
      <button
        v-if="lastChange"
        type="button"
        class="doc-fixed"
        :aria-expanded="showVersions"
        @click.stop="$emit('toggle-versions', paragraph.i)"
      >{{ $t('corrigé par :name, :date', { name: lastChange.by, date: formatDate(lastChange.at) }) }}<template v-if="versions.length > 1"> · {{ $tc(':count version|:count versions', versions.length + 1) }}</template></button>
    </div>

    <!-- Versions successives du passage -->
    <div v-if="showVersions && versions.length" class="doc-versions">
      <p class="font-semibold text-surface-800 mb-1.5">{{ $t('Versions de ce passage') }}</p>
      <ol class="space-y-2">
        <li v-for="v in timeline" :key="v.key" class="rounded-lg border border-surface-200 bg-white p-2.5">
          <p class="text-xs text-surface-500 mb-1">
            <template v-if="v.current">{{ $t('Version actuelle') }} · </template>
            {{ v.label }}
          </p>
          <p class="doc-version-text">{{ v.text }}</p>
          <button
            v-if="!v.current && canEdit"
            type="button"
            class="mt-1.5 text-xs font-semibold text-brand-700 dark:text-brand-300 hover:underline disabled:opacity-50"
            :disabled="busy"
            @click="$emit('restore', paragraph.i, v.text)"
          >↺ {{ $t('Rétablir ce texte') }}</button>
        </li>
      </ol>
    </div>

    <!-- Doutes en marge -->
    <DocumentNote
      v-for="n in notes"
      :key="n.id"
      :note="n"
      :can-edit="canEdit"
      @resolve="(note, v) => $emit('resolve', note, v)"
      @remove="(note) => $emit('remove', note)"
    />
  </div>
</template>

<script setup>
import { computed, nextTick, ref, watch } from 'vue';
import DocumentNote from '@/Components/DocumentNote.vue';
import { paragraphHtml } from '@/utils/documentText';
import { formatDate } from '@/utils/format';
import { t } from '@/i18n';

const props = defineProps({
  paragraph: { type: Object, required: true },
  text: { type: String, required: true },
  query: { type: String, default: '' },
  doubts: { type: Boolean, default: false },
  notes: { type: Array, default: () => [] },
  // Corrections du passage, la plus récente d'abord.
  versions: { type: Array, default: () => [] },
  canEdit: { type: Boolean, default: false },
  editing: { type: Boolean, default: false },
  draft: { type: String, default: '' },
  showVersions: { type: Boolean, default: false },
  busy: { type: Boolean, default: false },
});
const emit = defineEmits(['edit', 'flag', 'toggle-versions', 'tap', 'update:draft', 'save', 'cancel', 'restore', 'resolve', 'remove']);

const html = computed(() => paragraphHtml(props.text, { query: props.query, doubts: props.doubts }));
const openNotes = computed(() => props.notes.filter((n) => !n.resolved));
// Notes de l'éditeur, appels de note : un peu plus petit.
const footnote = computed(() => /^(\d+\.|\d+\)|\*\)|[¹²³⁴⁵⁶⁷⁸⁹]|Notes? de l)/.test(props.paragraph.text));
const lastChange = computed(() => props.versions.find((v) => !v.reverted) || null);

// Du plus récent au texte d'origine.
const timeline = computed(() => {
  const list = props.versions.filter((v) => !v.reverted);
  const out = list.map((v, k) => ({
    key: v.id,
    text: v.after,
    current: k === 0,
    label: t('corrigé par :name, :date', { name: v.by, date: formatDate(v.at) }),
  }));
  const first = list[list.length - 1];
  if (first) out.push({ key: 'origin', text: first.before, current: false, label: t('Texte d’origine') });
  return out;
});

// Téléphone (pas de survol) : un toucher ouvre les actions du passage.
const canTap = computed(() => (props.canEdit || props.versions.length) && !window.matchMedia?.('(pointer: fine)').matches);
function onTap() {
  if (!canTap.value) return;
  if (window.getSelection?.()?.toString()) return;
  emit('tap', props.paragraph.i);
}

const area = ref(null);
watch(() => props.editing, (on) => {
  if (on) nextTick(() => { area.value?.focus(); area.value?.scrollIntoView({ block: 'center', behavior: 'smooth' }); });
});
function save() {
  if (props.busy || !props.draft.trim()) return;
  emit('save', props.paragraph.i, props.draft);
}
</script>

<style scoped>
.doc-para { position: relative; margin: 0 0 0.9rem -0.5rem; padding: 0.1rem 0.5rem; border-radius: 0.4rem; }
.doc-para-text {
  font-family: var(--read, Georgia, serif); font-size: calc(17px * var(--fs, 1)); line-height: 1.7;
  color: var(--color-surface-800); white-space: pre-line; overflow-wrap: anywhere;
}
.doc-para.is-footnote .doc-para-text { font-size: calc(14px * var(--fs, 1)); color: var(--color-surface-600); }
.doc-para.is-flagged { box-shadow: inset 3px 0 0 var(--color-brand-600); }
.doc-para.is-tappable { cursor: pointer; }
.doc-para-text :deep(mark) { background: #fde68a; color: inherit; border-radius: 2px; padding: 0 1px; }
.doc-para-text :deep(.doc-doubt) { text-decoration: underline dotted #d97706 2px; text-underline-offset: 3px; }
.doc-acts { position: absolute; left: -2.1rem; top: 0.15rem; display: none; flex-direction: column; gap: 3px; }
.doc-acts button {
  width: 1.65rem; height: 1.65rem; border-radius: 999px; font-size: 13px; display: grid; place-items: center;
  background: var(--color-white, #fff); border: 1px solid var(--color-surface-200); color: var(--color-surface-600);
}
.doc-acts button:hover { color: var(--color-brand-700); border-color: var(--color-brand-300); }
@media (pointer: fine) {
  .doc-para:hover { background: var(--color-white, #fff); }
  .doc-para:hover .doc-acts, .doc-para:focus-within .doc-acts { display: flex; }
}
.doc-fixed {
  display: inline-block; margin-top: 0.15rem; font-size: 11.5px; font-weight: 600; color: #15803d;
  background: #f0fdf4; border-radius: 999px; padding: 1px 8px;
}
:global([data-theme='dark']) .doc-fixed { background: rgb(21 128 61 / 0.15); color: #86efac; }
.doc-edit {
  width: 100%; min-height: 9rem; font-family: var(--read, Georgia, serif); font-size: 16px; line-height: 1.6;
  padding: 0.6rem; border: 2px solid var(--color-brand-600); border-radius: 0.6rem; background: var(--color-white, #fff); resize: vertical;
}
.doc-mini { height: 2rem; padding: 0 0.8rem; border-radius: 999px; font-size: 13px; font-weight: 600; border: 1px solid var(--color-surface-300); background: var(--color-white, #fff); color: var(--color-surface-800); }
.doc-mini--primary { background: var(--color-brand-600); border-color: var(--color-brand-600); color: #fff; }
.doc-mini:disabled { opacity: 0.45; }
.doc-versions { margin: -0.3rem 0 1rem; padding: 0.75rem; border-radius: 0.75rem; background: var(--color-surface-100); font-size: 13px; }
.doc-version-text { font-family: var(--read, Georgia, serif); font-size: 14.5px; line-height: 1.55; color: var(--color-surface-800); white-space: pre-line; }
</style>
