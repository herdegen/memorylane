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
export function useContentTranslation(url, { source = null, always = false } = {}) {
  const page = usePage();
  const locale = computed(() => page.props.i18n?.locale ?? 'fr');
  // Bouton proposé seulement si le texte n'est pas déjà dans la langue du
  // lecteur (langue devinée ; à défaut, la famille écrit en français).
  const needed = computed(() => {
    if (!source) return true;
    const lang = detectLanguage([].concat(source()).filter(Boolean).join('\n'));
    return (lang ?? 'fr') !== locale.value;
  });
  const live = computed(() => !!page.props.i18n?.translation);
  const data = ref(null);
  // Sans DeepL, le bouton n'apparaît que si une traduction existe déjà : on
  // la cherche discrètement (histoires : toujours traduites à l'enregistrement).
  const cached = computed(() => !!data.value && Object.entries(data.value.texts ?? {}).some(([k, v]) => v && v !== k));
  const enabled = computed(() => needed.value && (always || live.value || cached.value));
  const label = computed(() => (LABELS[locale.value] ?? LABELS.fr)());
  const shown = ref(false);
  const loading = ref(false);
  const error = ref(null);
  const href = () => (typeof url === 'function' ? url() : url);

  async function fetchData() {
    ({ data: data.value } = await axios.get(href(), { params: { locale: locale.value } }));
  }
  // Nouvelle photo ou nouvelle fiche dans la même vue : on repart de zéro.
  watch([href, needed, live], ([, need, withKey], old) => {
    if (old && old[0] !== href()) { data.value = null; shown.value = false; error.value = null; }
    if (need && !withKey && !always && !data.value) fetchData().catch(() => {});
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
