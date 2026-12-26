<template>
  <!-- Invitation à activer les notifications. Jamais de demande automatique du
       navigateur : un clic explicite. `context` : l'accueil, ou le moment où ça
       a du sens (un récap vient d'être regardé, une histoire d'être lue). -->
  <div
    v-if="visible"
    class="relative flex flex-col gap-4"
    :class="bare ? '' : 'leaf sm:flex-row sm:items-center sm:gap-5'"
  >
    <div class="flex gap-4 flex-1 min-w-0" :class="bare ? '' : 'sm:items-center'">
      <span class="w-12 h-12 rounded-xl bg-brand-100 dark:bg-brand-500/15 flex items-center justify-center shrink-0" aria-hidden="true">
        <svg class="w-6 h-6 text-brand-700 dark:text-brand-300" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
          <path stroke-linecap="round" stroke-linejoin="round" d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9" />
        </svg>
      </span>
      <div class="min-w-0">
        <h2 class="text-base font-semibold text-surface-900">{{ text.title }}</h2>
        <p class="text-sm text-surface-600 mt-0.5">{{ text.body }}</p>
        <p v-if="needsIosInstall" class="text-sm text-surface-600 mt-1">{{ $t('Sur iPhone, il faut d’abord installer MemoryLane sur l’écran d’accueil : trois gestes, on vous montre.') }}</p>
      </div>
    </div>
    <div class="flex items-center gap-2 shrink-0" :class="bare ? 'w-full' : ''">
      <button v-if="needsIosInstall" type="button" class="btn-primary min-h-11" :class="{ 'flex-1': bare }" @click="showInstall = true">{{ $t('Voir comment faire') }}</button>
      <button v-else type="button" class="btn-primary min-h-11" :class="{ 'flex-1': bare }" :disabled="busy" @click="enable">{{ busy ? $t('Activation…') : $t('Activer') }}</button>
      <button type="button" class="btn-ghost min-h-11" @click="dismiss">{{ $t('Plus tard') }}</button>
    </div>
  </div>
  <InstallAppTutorial v-if="showInstall" device="ios" @close="showInstall = false" />
</template>

<script setup>
import { ref, computed, onMounted, defineAsyncComponent } from 'vue';
import { usePage } from '@inertiajs/vue3';
import axios from 'axios';
import { usePush } from '@/Composables/usePush';
import { useToast } from '@/Composables/useToast';
import { useCircle } from '@/Composables/useCircle';
import { t } from '@/i18n';

const InstallAppTutorial = defineAsyncComponent(() => import('@/Components/InstallAppTutorial.vue'));

const props = defineProps({
  context: { type: String, default: 'home' }, // home | recap | story
  // Dans une feuille : sans cadre, boutons en bas.
  bare: { type: Boolean, default: false },
});
// `ready` : oui/non, y a-t-il quelque chose à proposer ; `done` : réglé.
const emit = defineEmits(['ready', 'done']);

const { isFriends } = useCircle();
const page = usePage();
const toast = useToast();
const { currentEndpoint, needsIosInstall, canReceive, markImpossible, refresh, subscribe } = usePush();

const visible = ref(false);
const busy = ref(false);
const showInstall = ref(false);

const text = computed(() => ({
  recap: { title: t('En recevoir un par mois ?'), body: t('Un samedi par mois, un souvenir choisi pour vous : un album d’il y a 20 ou 30 ans, un proche au fil des ans…') },
  story: { title: t('Envie d’autres souvenirs ?'), body: t('Une fois par mois, un souvenir d’il y a longtemps ; et le matin, les anniversaires de vos proches. Jamais la nuit.') },
}[props.context] ?? {
  title: isFriends.value ? t('Recevoir les nouvelles du groupe') : t('Ne ratez plus l’anniversaire d’un proche'),
  body: isFriends.value
    ? t('Photos partagées dans vos cercles et résumé du dimanche. Rare et discret, jamais la nuit.')
    : t('Le matin, les anniversaires de la famille ; une fois par mois, un souvenir d’il y a longtemps. Jamais la nuit.'),
}));

onMounted(async () => {
  // iPhone hors application installée : Safari n'a pas les notifications, mais
  // on peut expliquer comment les avoir (la carte ne s'y affichait jamais).
  if (!page.props.push?.prompt_dismissed && !page.props.impersonating) {
    if (needsIosInstall) visible.value = true;
    else if (await canReceive()) {
      await refresh();
      visible.value = !currentEndpoint.value;
    }
  }
  emit('ready', visible.value);
});

const finish = () => {
  visible.value = false;
  emit('done');
};

const enable = async () => {
  busy.value = true;
  try {
    const data = await subscribe();
    if (!data) toast.info(t('Vous avez refusé les notifications pour ce site.'));
    else toast.success(t('Notifications activées. Réglez-les à tout moment depuis votre profil.'));
    finish();
  } catch (e) {
    // Accord donné mais service d'envoi absent (certains navigateurs) : la
    // proposition disparaît de cet appareil. Une panne réseau, non.
    if (!e?.response && e?.name === 'AbortError') {
      markImpossible();
      finish();
    }
    toast.error(t("Impossible d'activer les notifications sur cet appareil."));
  } finally {
    busy.value = false;
  }
};

// « Plus tard » : on n'en reparle pas avant deux mois (cf. HandleInertiaRequests).
const dismiss = async () => {
  if (page.props.push) page.props.push.prompt_dismissed = true;
  finish();
  try {
    await axios.post('/push/prompt-dismiss');
  } catch {
    // Sans gravité : l'invitation reviendra à la prochaine visite.
  }
};
</script>
