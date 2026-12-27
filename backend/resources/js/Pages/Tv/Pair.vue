<template>
  <!-- Écran d'une télévision pas encore reliée : un code et un QR à valider
       depuis le téléphone. La TV interroge le serveur toutes les 3 s et
       s'ouvre d'elle-même une fois le code validé. -->
  <Head :title="$t('Relier la télévision')" />
  <TvLayout bare fill :hints="[]">
    <div class="flex-1 grid grid-cols-[minmax(0,1.1fr)_minmax(0,1fr)] gap-24 items-center px-24 py-[3.375rem]">
      <div class="flex flex-col gap-10">
        <div class="font-display text-[3rem] font-bold flex items-center gap-5"><svg viewBox="0 0 64 64" class="w-20 h-20 shrink-0" aria-hidden="true"><rect x="18" y="7" width="40" height="40" fill="#7d7566" transform="rotate(15 38 27)"/><g transform="rotate(-5 32 32)"><path d="M11 11h42v42H11z" fill="#f7f2ea" stroke="#12100c" stroke-width="2.2"/><path d="M8 8h17l-17 17z" fill="#fcd34d" stroke="#12100c" stroke-width="1.8" stroke-linejoin="round"/><path d="M56 56h-17l17 -17z" fill="#fcd34d" stroke="#12100c" stroke-width="1.8" stroke-linejoin="round"/><path d="M20.40 23.90Q20.78 23.90 20.91 23.98Q21.03 24.07 21.02 24.44L20.28 38.88Q20.27 39.32 20.18 39.54Q20.10 39.75 19.60 39.75L17.51 39.75Q17.17 39.75 17.08 39.85Q17.00 39.95 17.00 40.29L17.00 41.76Q17.00 42.21 17.11 42.32Q17.23 42.44 17.68 42.44L25.56 42.44Q26.00 42.44 26.17 42.34Q26.34 42.24 26.34 41.79L26.34 40.37Q26.34 39.96 26.23 39.85Q26.11 39.75 25.70 39.75L23.91 39.75Q23.31 39.75 23.20 39.54Q23.08 39.32 23.10 38.79L23.64 26.52Q23.67 25.70 23.70 25.38Q23.74 25.06 23.86 25.06Q24.05 25.06 24.17 25.49Q24.30 25.92 24.42 26.49Q24.54 27.05 24.68 27.48L29.65 42.05Q29.79 42.45 29.96 42.62Q30.12 42.79 30.68 42.79L32.28 42.79Q32.78 42.79 32.93 42.66Q33.08 42.54 33.20 42.17L38.11 27.62Q38.30 27.10 38.42 26.63Q38.55 26.16 38.68 25.87Q38.81 25.58 38.96 25.58Q39.13 25.58 39.14 26.08Q39.15 26.57 39.10 27.29Q39.06 28.02 39.08 28.70L39.42 39.08Q39.43 39.46 39.30 39.61Q39.17 39.75 38.76 39.75L36.91 39.75Q36.49 39.75 36.37 39.86Q36.25 39.97 36.25 40.41L36.25 41.79Q36.25 42.21 36.38 42.32Q36.51 42.44 36.91 42.44L46.41 42.44Q46.83 42.44 46.92 42.29Q47.00 42.15 47.00 41.74L47.00 40.30Q47.00 39.92 46.93 39.83Q46.86 39.75 46.48 39.75L44.31 39.75Q43.93 39.75 43.86 39.63Q43.79 39.52 43.77 39.15L43.22 24.59Q43.21 24.18 43.29 24.04Q43.38 23.90 43.80 23.90L45.56 23.90Q46.05 23.90 46.14 23.79Q46.22 23.67 46.22 23.19L46.22 21.78Q46.22 21.31 46.06 21.26Q45.90 21.21 45.47 21.21L38.07 21.21Q37.60 21.21 37.51 21.30Q37.42 21.39 37.29 21.75L32.79 34.75Q32.61 35.29 32.50 35.56Q32.40 35.83 32.23 35.83Q32.07 35.83 31.97 35.38Q31.87 34.94 31.69 34.38L27.67 22.13Q27.57 21.82 27.51 21.61Q27.46 21.41 27.29 21.31Q27.13 21.21 26.69 21.21L18.61 21.21Q18.26 21.21 18.09 21.25Q17.92 21.28 17.92 21.66L17.92 23.36Q17.92 23.74 18.01 23.82Q18.10 23.90 18.50 23.90L20.40 23.90z" fill="#12100c"/></g></svg>MemoryLane</div>
        <h1 class="font-display text-[4.5rem] leading-[1.08] font-bold">{{ $t('Relier cette télévision à votre compte') }}</h1>
        <ol class="flex flex-col gap-7 text-[2rem] leading-[1.35] text-[#e7e0d6]">
          <li class="flex gap-5.5 items-start">
            <span class="tv-step">1</span>
            <span>
              <Trans text="Sur votre téléphone, scannez le code, ou ouvrez :link">
                <template #link><strong class="text-[#f7f2ea]">{{ linkLabel }}</strong></template>
              </Trans>
            </span>
          </li>
          <li class="flex gap-5.5 items-start">
            <span class="tv-step">2</span>
            <span>{{ $t('Connecté à votre compte, entrez le code ci-contre') }}</span>
          </li>
          <li class="flex gap-5.5 items-start">
            <span class="tv-step">3</span>
            <span>{{ $t('La télévision s\'ouvre toute seule. Rien à taper à la télécommande.') }}</span>
          </li>
        </ol>
      </div>

      <div class="rounded-[2.25rem] bg-[#211d17] p-16 flex flex-col items-center gap-10">
        <div class="w-[21.25rem] h-[21.25rem] rounded-3xl bg-snow p-7 flex items-center justify-center">
          <img v-if="qr" :src="qr" :alt="$t('QR code vers la page de liaison, avec le code')" class="w-full h-full" />
        </div>
        <div class="flex flex-col items-center gap-3">
          <span class="text-[1.625rem] text-[#b9ad9c]">{{ linked ? $t('C\'est relié !') : $t('Votre code') }}</span>
          <span class="text-[7rem] font-extrabold tracking-[.12em] text-[#fcd34d] tabular-nums">{{ linked ? '✓' : display }}</span>
          <span class="text-[1.5rem] text-[#a89c8b]">{{ status }}</span>
        </div>
      </div>
    </div>
  </TvLayout>
</template>

<script setup>
import { ref, computed, onMounted, onBeforeUnmount } from 'vue';
import { Head } from '@inertiajs/vue3';
import axios from 'axios';
import TvLayout from '@/Layouts/TvLayout.vue';
import Trans from '@/Components/Trans.vue';
import { t, tc } from '@/i18n';

const props = defineProps({
  linkLabel: String,
  minutes: Number,
});

const code = ref('');
const qr = ref('');
const remaining = ref(0);
const linked = ref(false);
const failed = ref(false);

const display = computed(() => (code.value ? `${code.value.slice(0, 3)} ${code.value.slice(3)}` : '··· ···'));
const status = computed(() => {
  if (linked.value) return t('Ouverture…');
  if (failed.value) return t('Pas de connexion. Nouvel essai dans un instant…');
  const m = Math.ceil(remaining.value / 60);
  return tc('Valable :count minute · un nouveau code s\'affiche ensuite|Valable :count minutes · un nouveau code s\'affiche ensuite', m);
});

let poll = null;
let tick = null;

const newCode = async () => {
  try {
    const { data } = await axios.post('/tv/ecran/code');
    code.value = data.code;
    qr.value = data.qr;
    remaining.value = data.expires_in;
    failed.value = false;
  } catch (e) {
    failed.value = true;
    code.value = '';
    // Session trop vieille (jeton CSRF périmé) : on repart d'une page neuve.
    if (e.response?.status === 419) window.location.reload();
  }
};

const check = async () => {
  if (!code.value) return newCode();
  try {
    const { data } = await axios.get('/tv/ecran/code');
    if (data.status === 'linked') {
      linked.value = true;
      clearInterval(poll);
      window.location.href = data.redirect;
    } else if (data.status === 'expired') {
      await newCode();
    }
  } catch (e) {
    failed.value = true;
  }
};

onMounted(async () => {
  await newCode();
  poll = setInterval(check, 3000);
  tick = setInterval(() => { remaining.value = Math.max(0, remaining.value - 1); }, 1000);
});
onBeforeUnmount(() => {
  clearInterval(poll);
  clearInterval(tick);
});
</script>

<style scoped>
.tv-step { width: 3.5rem; height: 3.5rem; flex: none; border-radius: 999px; background: #3a2f1e; color: #fcd34d; font-weight: 800; display: flex; align-items: center; justify-content: center; }
</style>
