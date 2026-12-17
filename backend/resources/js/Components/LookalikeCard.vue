<template>
  <!-- « Qui ressemble à qui ? » : la personne du jour, ses sosies dans la
       famille (note de jeu relative) et les deux visages les plus proches. -->
  <section v-if="card" class="space-y-4">
    <h2 class="text-sm font-semibold uppercase tracking-wider text-surface-400">{{ $t('Qui ressemble à qui ?') }}</h2>

    <div class="flex flex-col sm:flex-row bg-white border border-surface-200 rounded-2xl overflow-hidden shadow-warm-md">
      <!-- Les deux visages côte à côte (téléphone : bord à bord en haut ;
           ordinateur : encadrés à gauche, centrés en hauteur) -->
      <div v-if="card.pair" class="shrink-0 sm:self-center sm:p-5 sm:pr-0">
        <div class="relative grid grid-cols-2 sm:w-80 gap-px bg-surface-200 sm:rounded-xl overflow-hidden">
          <Link
            v-for="(face, i) in card.pair"
            :key="face.media_id + i"
            :href="`/media/${face.media_id}`"
            class="relative block group"
          >
            <FaceCrop :face="face" :alt="pairNames[i]" class="group-hover:opacity-90 transition-opacity" />
            <span class="absolute inset-x-0 bottom-0 bg-linear-to-t from-black/70 to-transparent px-2.5 pt-6 pb-2 text-white">
              <span class="block text-sm font-semibold leading-tight truncate">{{ pairNames[i] }}</span>
              <span v-if="face.year" class="block text-[11px] text-white/80">{{ face.year }}</span>
            </span>
          </Link>
          <!-- Pastille « ≈ » à la jonction des deux photos -->
          <span
            class="absolute left-1/2 top-1/2 -translate-x-1/2 -translate-y-1/2 w-9 h-9 rounded-full bg-white text-brand-700 shadow-warm-md flex items-center justify-center text-lg font-bold pointer-events-none"
            aria-hidden="true"
          >≈</span>
        </div>
      </div>

      <div class="flex-1 min-w-0 p-5 sm:p-6 flex flex-col gap-4">
        <!-- La personne du jour -->
        <Link :href="`/people/${card.person.id}`" class="flex items-center gap-3 group">
          <PersonAvatar :person="card.person" size="12" class="ring-2 ring-brand-200" />
          <span class="min-w-0">
            <span class="block text-xs font-semibold uppercase tracking-widest text-brand-700">{{ $t('Aujourd\'hui') }}</span>
            <span class="block font-display text-xl sm:text-2xl font-semibold text-surface-900 leading-tight group-hover:underline">
              {{ $t(':name ressemble à…', { name: card.person.first_name }) }}
            </span>
          </span>
        </Link>

        <!-- Ses sosies -->
        <ol class="flex flex-col gap-2.5">
          <li v-for="l in card.lookalikes" :key="l.id">
            <Link
              :href="`/people/${l.id}`"
              class="flex items-center gap-3 rounded-xl px-2 py-1.5 -mx-2 hover:bg-surface-50 transition"
            >
              <PersonAvatar :person="l" size="10" />
              <span class="flex-1 min-w-0">
                <span class="block text-sm font-semibold text-surface-900 truncate">{{ l.name }}</span>
                <span v-if="l.relation" class="block text-xs text-surface-500 truncate">{{ l.relation }}</span>
              </span>
              <span class="shrink-0 flex flex-col items-end gap-1">
                <!-- Jauge de jeu (5 crans), relative à la famille -->
                <span class="flex gap-0.5" role="img" :aria-label="l.label">
                  <span
                    v-for="n in 5"
                    :key="n"
                    class="w-3.5 sm:w-4 h-1.5 rounded-full"
                    :class="n <= l.level ? 'bg-brand-500' : 'bg-surface-200'"
                  ></span>
                </span>
                <span class="text-[11px] font-medium text-surface-500 whitespace-nowrap">{{ l.label }}</span>
              </span>
            </Link>
          </li>
        </ol>

        <p class="text-xs text-surface-400 mt-auto">
          {{ $t('Pour le jeu : d’après les visages reconnus sur vos photos.') }}
        </p>
      </div>
    </div>
  </section>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import axios from 'axios';
import FaceCrop from '@/Components/FaceCrop.vue';
import PersonAvatar from '@/Components/PersonAvatar.vue';

// Calcul mis en cache côté serveur pour la journée : chargé après la page
// pour ne pas retarder l'accueil. Rien ne s'affiche sans candidat.
const card = ref(null);

onMounted(async () => {
  try {
    const { data } = await axios.get('/dashboard/lookalike');
    card.value = data.lookalike || null;
  } catch {
    // Sans gravité : la carte n'apparaît simplement pas.
  }
});

// Prénom sous chaque photo de la paire (personne du jour, puis son sosie).
const pairNames = computed(() => {
  const c = card.value;
  if (!c?.pair) return [];
  const byId = Object.fromEntries([c.person, ...c.lookalikes].map((p) => [p.id, p.first_name]));
  return c.pair.map((f) => byId[f.person_id] || '');
});
</script>
