<template>
  <!-- « Demander de l'aide » : choisir un ou plusieurs proches, un mot, envoyer.
       Ils reçoivent un mail qui mène à /albums/{id}/aider. -->
  <BaseModal :title="$t('Demander de l’aide')" max-width="md" @close="$emit('close')">
    <div class="px-6 py-5 space-y-5">
      <p class="text-sm text-surface-600">
        {{ $t('Un proche reconnaît sûrement des visages ou se souvient de ces photos. Il reçoit un e-mail qui ouvre le « Qui est-ce ? » de cet album, puis peut dater et raconter les photos.') }}
      </p>

      <div>
        <p class="text-sm font-semibold text-surface-900 mb-2">{{ $t('À qui ?') }}</p>
        <input v-if="people.length > 8" v-model="query" type="search" class="form-input w-full mb-2" :placeholder="$t('Prénom, nom…')" :aria-label="$t('Chercher un proche')" />
        <p v-if="loading" class="text-sm text-surface-500">{{ $t('Chargement…') }}</p>
        <p v-else-if="!people.length" class="text-sm text-surface-500">{{ $t('Aucun proche de vos cercles n’a encore de compte.') }}</p>
        <ul v-else class="max-h-64 overflow-y-auto divide-y divide-surface-200 border-y border-surface-200">
          <li v-for="p in shown" :key="p.id">
            <label class="flex items-center gap-3 min-h-12 py-1.5" :class="p.can_ask ? 'cursor-pointer' : 'opacity-60'">
              <input v-model="picked" type="checkbox" :value="p.id" :disabled="!p.can_ask || (picked.length >= 5 && !picked.includes(p.id))" class="w-5 h-5 rounded-sm border-surface-300" />
              <span class="min-w-0">
                <span class="block text-[15px] font-medium text-surface-900 truncate">{{ p.name }}</span>
                <span class="block text-xs text-surface-500">{{ hint(p) }}</span>
              </span>
            </label>
          </li>
        </ul>
      </div>

      <label class="block">
        <span class="text-sm font-semibold text-surface-900">{{ $t('Un petit mot (facultatif)') }}</span>
        <textarea v-model="message" rows="3" maxlength="1000" class="form-input w-full mt-1" :placeholder="$t('Tu te souviens de qui est sur ces photos ?')"></textarea>
      </label>

      <p v-if="opens.length" class="text-sm text-surface-700 border-l-2 border-brand-500 pl-3">
        {{ $tc(':names ne voit pas encore cet album : l’envoi lui en donne l’accès.|:names ne voient pas encore cet album : l’envoi leur en donne l’accès.', opens.length, { names: opens.join(', ') }) }}
      </p>
    </div>
    <template #footer>
      <button type="button" class="btn-ghost" @click="$emit('close')">{{ $t('Annuler') }}</button>
      <button type="button" class="btn-primary" :disabled="!picked.length || sending" @click="send">{{ sending ? $t('Envoi…') : $t('Envoyer la demande') }}</button>
    </template>
  </BaseModal>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue';
import axios from 'axios';
import BaseModal from '@/Components/BaseModal.vue';
import { useToast } from '@/Composables/useToast';
import { apiError } from '@/utils/apiError';
import { formatDate } from '@/utils/format';
import { normalize } from '@/utils/personSearch';
import { t } from '@/i18n';

const props = defineProps({ albumId: { type: String, required: true } });
const emit = defineEmits(['close']);
const toast = useToast();

const people = ref([]);
const loading = ref(true);
const query = ref('');
const picked = ref([]);
const message = ref('');
const sending = ref(false);

const shown = computed(() => {
  const q = normalize(query.value);
  return q ? people.value.filter((p) => normalize(p.name).includes(q)) : people.value;
});
const opens = computed(() => people.value.filter((p) => picked.value.includes(p.id) && !p.has_access).map((p) => p.name.split(' ')[0]));
const hint = (p) => {
  if (p.asked_at) return t('Demande envoyée le :date', { date: formatDate(p.asked_at) });
  if (p.on_album) return t('Sur des photos de l’album');
  return p.has_access ? t('Voit déjà l’album') : t('Ne voit pas encore l’album');
};

onMounted(async () => {
  try {
    people.value = (await axios.get(`/albums/${props.albumId}/help/candidates`)).data.people;
  } catch (e) {
    toast.error(apiError(e, t('Impossible de charger la liste.')));
  } finally {
    loading.value = false;
  }
});

const send = async () => {
  if (sending.value) return;
  sending.value = true;
  try {
    const { data } = await axios.post(`/albums/${props.albumId}/help`, { user_ids: picked.value, message: message.value });
    toast.success(data.message);
    emit('close');
  } catch (e) {
    toast.error(apiError(e, t('La demande n’est pas partie.')));
  } finally {
    sending.value = false;
  }
};
</script>
