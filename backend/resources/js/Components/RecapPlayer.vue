<template>
  <FullscreenSlideshow ref="slideshow" :slides="slides" :photo-duration="4500" ken-burns big-captions :title="title" @close="onClose" />
  <!-- Un récap vient d'être regardé : le bon moment pour en proposer d'autres. -->
  <BottomSheet :open="invite" @close="invite = false">
    <div class="pt-2"><PushPromptCard context="recap" bare @done="invite = false" /></div>
  </BottomSheet>
  <!-- Vérifie, sans rien montrer, qu'il y a quelque chose à proposer. -->
  <div v-if="asking" hidden><PushPromptCard context="recap" @ready="onReady" /></div>
</template>

<script setup>
import { ref, nextTick } from 'vue';
import axios from 'axios';
import BottomSheet from '@/Components/BottomSheet.vue';
import FullscreenSlideshow from '@/Components/FullscreenSlideshow.vue';
import PushPromptCard from '@/Components/PushPromptCard.vue';
import { slideUrl } from '@/utils/media';
import { useToast } from '@/Composables/useToast';
import { t } from '@/i18n';

// Lecteur de récap : charge les diapositives (cartes + photos) et les joue
// en plein écran ; marque le récap comme vu.
const emit = defineEmits(['seen']);
const toast = useToast();
const slideshow = ref(null);
const slides = ref([]);
const title = ref('');
let loading = false;

const play = async (recap) => {
  if (loading) return;
  loading = true;
  try {
    const { data } = await axios.get(recap.url);
    const media = new Map((data.media || []).map((m) => [m.id, m]));
    slides.value = data.slides.map((s, i) => {
      if (s.type === 'card') return { key: `card-${i}`, type: 'card', card: s.card };
      const m = media.get(s.media_id);
      return m ? { key: m.id, type: 'photo', src: slideUrl(m), chapter: s.chapter, label: s.label || null } : null;
    }).filter(Boolean);
    title.value = data.title;
    await nextTick();
    slideshow.value?.open(0);
    startedAt = Date.now();
    // Même déjà vu : on retient ce qu'il contient aujourd'hui, pour signaler la suite.
    if (recap.key) {
      axios.post('/recaps/seen', { key: recap.key }).catch(() => {});
      emit('seen', recap.key);
    }
  } catch {
    toast.error(t('Impossible d’ouvrir ce récap.'));
  } finally {
    loading = false;
  }
};

// Une seule fois par visite, et seulement si le récap a été regardé un peu.
const invite = ref(false);
const asking = ref(false);
let startedAt = 0;
let asked = false;
const onClose = () => {
  if (asked || Date.now() - startedAt < 12000) return;
  asked = true;
  asking.value = true;
};
const onReady = (ok) => {
  asking.value = false;
  invite.value = ok;
};

defineExpose({ play });
</script>
