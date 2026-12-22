import { t } from '@/i18n';

// Ressemblance d'une suggestion, en mots : « 8 % » ne dit rien à personne, et
// laissait croire à une proposition sérieuse. En dessous de LIKELY, on ne
// propose jamais la confirmation en un geste.
export const LIKELY = 0.5;
export const VERY_LIKELY = 0.75;

export const scoreLabel = (score) => (score >= VERY_LIKELY ? t('Ressemble beaucoup')
  : score >= LIKELY ? t('Ressemble')
    : score >= 0.25 ? t('Ressemble un peu') : t('Peu probable'));
