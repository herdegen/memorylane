import { computed, ref, watch } from 'vue';
import axios from 'axios';
import { usePage } from '@inertiajs/vue3';
import { t } from '@/i18n';
import { apiError } from '@/utils/apiError';
import { detectLanguage } from '@/utils/textLanguage';

// Libellé du bouton, dans la langue de l'interface : « Traduire en allemand ».
const LABELS = {
  fr: () => t('Traduire en français'),
  en: () => t('Traduire en anglais'),
  es: () => t('Traduire en espagnol'),
  de: () => t('Traduire en allemand'),
};

/**
 * Traduction automatique d'un contenu de la famille (histoire, photo, notes)
 * dans la langue du lecteur, à la demande. `url` : /stories/{id}/translation…
 * La traduction reste en mémoire : basculer original / traduction est instantané.
 */
export function useContentTranslation(url, { source = null, always = false, texts = null } = {}) {
  const page = usePage();
  const locale = computed(() => page.props.i18n?.locale ?? 'fr');
  // Bouton proposé seulement si le texte n'est pas déjà dans la langue du
  // lecteur (langue devinée ; à défaut, la famille écrit en français).
  const needed = computed(() => {
    if (!source) return true;
    // Chaque texte compte (un titre français au-dessus d'une transcription allemande…).
    const texts = [].concat(source()).filter(Boolean);
    if (!texts.length) return false;
    const langs = texts.map((t) => detectLanguage(t));
    const known = langs.filter(Boolean);
    // Textes trop courts pour deviner : la famille écrit en français.
    return (known.length ? known : ['fr']).some((l) => l !== locale.value) || (langs.includes(null) && locale.value !== 'fr');
  });
  const live = computed(() => !!page.props.i18n?.translation);
  const data = ref(null);
  // Sans DeepL, le bouton n'apparaît que si une traduction existe déjà : on
  // la cherche discrètement (histoires : toujours traduites à l'enregistrement).
  const cached = computed(() => !!data.value && Object.entries(data.value.texts ?? {}).some(([k, v]) => v && v !== k));
  const enabled = computed(() => needed.value && (always || (live.value && !texts) || cached.value));
  const label = computed(() => (LABELS[locale.value] ?? LABELS.fr)());
  const shown = ref(false);
  const loading = ref(false);
  const error = ref(null);
  const href = () => (typeof url === 'function' ? url() : url);

  async function fetchData() {
    // Textes déjà affichés (moments, albums) : seulement ce qui est déjà traduit.
    if (texts) {
      ({ data: data.value } = await axios.post('/translations/lookup', { locale: locale.value, texts: texts().filter(Boolean) }));
      return;
    }
    ({ data: data.value } = await axios.get(href(), { params: { locale: locale.value } }));
  }
  // Nouvelle photo, nouvelle fiche ou nouveaux textes dans la même vue : on repart de zéro.
  const textsKey = () => (texts ? texts().filter(Boolean).join('\u0001') : '');
  watch([href, textsKey, needed, live], ([h, k, need, withKey], old) => {
    if (old && (old[0] !== h || old[1] !== k)) { data.value = null; shown.value = false; error.value = null; }
    if (texts && !k) return;
    if (need && (texts || !withKey) && !always && !data.value) fetchData().catch(() => {});
  }, { immediate: true });

  async function toggle() {
    if (shown.value) { shown.value = false; return; }
    if (!data.value) {
      loading.value = true;
      error.value = null;
      try {
        await fetchData();
      } catch (e) {
        error.value = apiError(e, t('La traduction n’a pas pu être faite. Réessayez dans un moment.'));
        return;
      } finally {
        loading.value = false;
      }
    }
    shown.value = true;
  }

  /** Le texte traduit quand la traduction est affichée, sinon l'original. */
  const text = (original) => (shown.value && original ? (data.value?.texts?.[original] ?? data.value?.texts?.[original.trim()] ?? original) : original);

  /** Pareil, ligne à ligne (notes d'une fiche). */
  const lines = (original) => (shown.value && original ? original.split('\n').map((l) => data.value?.texts?.[l.trim()] ?? l).join('\n') : original);

  return { enabled, label, data, shown, loading, error, toggle, text, lines };
}
