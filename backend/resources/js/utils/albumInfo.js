import { t, tc, intlLocale } from '@/i18n';

// Qui voit l'album, du plus large au plus restreint : un cercle, des
// personnes choisies, les personnes identifiées sur ses photos, un lien
// anonyme ; sinon privé (ou « partagé » pour un album d'un autre).
export function albumAudience(a) {
  if (a.is_owner === false) {
    return { label: a.user?.name ? t('Partagé par :name', { name: a.user.name }) : t('Partagé avec moi'), title: t('Partagé avec vous') };
  }
  if (a.households_count > 0) return { label: t('Cercle'), title: t('Partagé avec le cercle') };
  if (a.accesses_count > 0) return { label: tc(':count personne|:count personnes', a.accesses_count), title: t('Partagé avec des personnes choisies') };
  if (a.share_with_tagged) return { label: t('Personnes identifiées'), title: t('Visible des personnes identifiées sur ses photos') };
  if (a.has_share_link || a.share_url) return { label: t('Lien'), title: t('Partagé par un lien') };
  return { label: t('Privé'), title: t('Privé : vous seul le voyez') };
}

// « juin 2020 », « 2018 », ou « 2009 → 2018 » pour un album sur plusieurs années.
export function albumPeriod(first, last) {
  if (!first) return null;
  if (!last || first.slice(0, 7) === last.slice(0, 7)) {
    return new Date(`${first.slice(0, 10)}T12:00:00`).toLocaleDateString(intlLocale(), { month: 'long', year: 'numeric' });
  }
  if (first.slice(0, 4) === last.slice(0, 4)) return first.slice(0, 4);
  return `${first.slice(0, 4)} → ${last.slice(0, 4)}`;
}
