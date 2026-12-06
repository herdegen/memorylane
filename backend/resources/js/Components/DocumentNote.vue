<template>
  <div class="doc-note" :class="{ 'is-resolved': note.resolved }">
    <p>
      <b>{{ kindLabel }}</b><template v-if="note.body"> — {{ note.body }}</template>
    </p>
    <p class="doc-note-meta">
      {{ $t('Signalé par :name, :date', { name: note.by, date: formatDate(note.at) }) }}
      <template v-if="note.resolved"> · {{ note.resolved_by ? $t('réglé par :name', { name: note.resolved_by }) : $t('réglé') }}</template>
      <template v-if="canEdit">
        ·
        <button v-if="!note.resolved" type="button" @click="$emit('resolve', note, true)">{{ $t('C’est réglé') }}</button>
        <button v-else type="button" @click="$emit('resolve', note, false)">{{ $t('Rouvrir') }}</button>
      </template>
      <button v-if="note.can_delete" type="button" class="ml-2" @click="$emit('remove', note)">{{ $t('Supprimer') }}</button>
    </p>
  </div>
</template>

<script setup>
import { computed } from 'vue';
import { formatDate } from '@/utils/format';
import { t } from '@/i18n';

const props = defineProps({
  note: { type: Object, required: true },
  canEdit: { type: Boolean, default: false },
});
defineEmits(['resolve', 'remove']);

const kindLabel = computed(() => ({
  misread: t('Mot mal lu'),
  translation: t('Traduction à revoir'),
  inconsistency: t('Incohérence avec un autre document'),
  other: t('Remarque'),
}[props.note.kind] || t('Remarque')));
</script>

<style scoped>
.doc-note { margin: -0.4rem 0 0.9rem; padding: 0.6rem 0.75rem; border-radius: 0.6rem; background: #fffbeb; border: 1px solid #fef3c7; font-size: 13.5px; color: var(--color-surface-700); }
:global([data-theme='dark']) .doc-note { background: rgb(217 119 6 / 0.12); border-color: rgb(217 119 6 / 0.3); }
.doc-note b { color: var(--color-surface-900); }
.doc-note.is-resolved { background: transparent; border-style: dashed; border-color: var(--color-surface-300); opacity: 0.75; }
.doc-note-meta { margin-top: 0.2rem; font-size: 11.5px; color: var(--color-surface-500); }
.doc-note-meta button { color: var(--color-brand-700); font-weight: 600; font-size: 12px; }
:global([data-theme='dark']) .doc-note-meta button { color: var(--color-brand-300); }
</style>
