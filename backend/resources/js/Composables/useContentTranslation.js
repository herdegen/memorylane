import { computed, ref } from 'vue';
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
  // Les histoires sont traduites à l'enregistrement : pas besoin de DeepL pour les lire.
  const enabled = computed(() => (always || !!page.props.i18n?.translation) && needed.value);
  const label = computed(() => (LABELS[locale.value] ?? LABELS.fr)());
  const data = ref(null);
  const shown = ref(false);
  const loading = ref(false);
  const error = ref(null);

  async function toggle() {
    if (shown.value) { shown.value = false; return; }
    if (!data.value) {
      loading.value = true;
      error.value = null;
      try {
        ({ data: data.value } = await axios.get(typeof url === 'function' ? url() : url, { params: { locale: locale.value } }));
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

  return { enabled, label, data, shown, loading, error, toggle, text };
}
