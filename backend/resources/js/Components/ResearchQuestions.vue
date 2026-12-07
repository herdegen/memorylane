<template>
  <!-- Questions que les archives ne tranchent pas, sur cette fiche : chacun
       peut dire ce qu'il sait (« Je sais quelque chose »). -->
  <section v-if="questions.length" id="questions" class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 mt-8 scroll-mt-16">
    <div class="mb-3">
      <h2 class="font-display text-xl sm:text-2xl font-bold text-surface-900">{{ $t('Questions ouvertes') }}</h2>
      <p class="text-sm text-surface-500 mt-0.5">{{ $t('Ce que les archives ne disent pas. Si vous savez quelque chose, même un souvenir vague, dites-le.') }}</p>
    </div>
    <div class="grid gap-3 lg:grid-cols-2">
      <article v-for="q in questions" :key="q.id" class="rounded-2xl bg-white border border-surface-200 px-4 py-4 flex flex-col gap-3">
        <div>
          <h3 class="font-display text-lg font-bold text-surface-900 leading-snug">{{ q.question }}</h3>
          <p v-if="q.details" class="text-sm text-surface-600 mt-1 whitespace-pre-line" :class="{ 'line-clamp-4': !expanded[q.id] }">{{ q.details }}</p>
          <button v-if="q.details && q.details.length > 260" type="button" class="text-xs font-semibold text-brand-700 hover:underline mt-1" @click="expanded[q.id] = !expanded[q.id]">
            {{ expanded[q.id] ? $t('Réduire') : $t('Lire la suite') }}
          </button>
        </div>

        <div v-if="q.documents.length" class="flex flex-wrap gap-2">
          <Link v-for="d in q.documents" :key="d.id" :href="`/media/${d.id}`" class="flex items-center gap-2 rounded-xl border border-surface-200 pr-3 hover:border-brand-400 max-w-full">
            <img :src="d.thumbnail_url" alt="" class="w-12 h-12 rounded-l-xl object-cover shrink-0" loading="lazy" />
            <span class="text-xs text-surface-700 line-clamp-2">{{ d.title }}</span>
          </Link>
        </div>

        <ul v-if="q.replies.length" class="space-y-2">
          <li v-for="r in q.replies" :key="r.id" class="rounded-xl bg-surface-50 px-3 py-2 text-sm">
            <p class="text-surface-800 whitespace-pre-line">{{ r.body }}</p>
            <p class="text-xs text-surface-500 mt-1">
              {{ r.author || $t('Un membre de la famille') }}<span v-if="r.date"> · {{ formatDate(r.date) }}</span>
              <button v-if="r.mine" type="button" class="ml-2 text-surface-400 hover:text-red-600 hover:underline" @click="remove(r)">{{ $t('Retirer') }}</button>
            </p>
          </li>
        </ul>

        <form v-if="open[q.id]" class="flex flex-col gap-2" @submit.prevent="send(q)">
          <textarea v-model="drafts[q.id]" rows="3" class="form-input" :placeholder="$t('Ce que vous savez, d’où vous le tenez…')" :aria-label="$t('Votre réponse')"></textarea>
          <div class="flex gap-2">
            <button type="submit" class="btn-primary btn-sm" :disabled="!drafts[q.id]?.trim() || sending">{{ $t('Envoyer') }}</button>
            <button type="button" class="btn-secondary btn-sm" @click="open[q.id] = false">{{ $t('Annuler') }}</button>
          </div>
        </form>
        <button v-else type="button" class="btn-secondary btn-sm self-start" @click="open[q.id] = true">{{ $t('Je sais quelque chose') }}</button>
      </article>
    </div>
  </section>
</template>

<script setup>
import { reactive, ref } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import { formatDate } from '@/utils/format';

defineProps({
  // [{ id, question, details, documents: [{ id, title, thumbnail_url }], replies: [{ id, body, author, mine, date }] }]
  questions: { type: Array, default: () => [] },
});

const open = reactive({});
const drafts = reactive({});
const expanded = reactive({});
const sending = ref(false);

const send = (q) => {
  const body = drafts[q.id]?.trim();
  if (!body) return;
  sending.value = true;
  router.post(`/research-questions/${q.id}/replies`, { body }, {
    preserveScroll: true,
    onSuccess: () => { drafts[q.id] = ''; open[q.id] = false; },
    onFinish: () => { sending.value = false; },
  });
};

const remove = (r) => router.delete(`/research-question-replies/${r.id}`, { preserveScroll: true });
</script>
