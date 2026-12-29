import { t } from '@/i18n';

// Genres de couverture (Components/StoryBook.vue ; mêmes clés que Story::COVER_STYLES).
export const COVER_STYLES = ['cloth', 'portrait', 'place', 'art', 'thriller', 'leather', 'print', 'arms'];
export const coverStyleLabel = (key) => ({
  cloth: t('Toile'),
  portrait: t('Biographie'),
  place: t('Récit, voyage'),
  art: t('Livre d’art'),
  thriller: t('Polar'),
  leather: t('Vieux cuir'),
  print: t('Gravure'),
  arms: t('Blason'),
}[key]);

export const COVER_COLORS = ['#1f4d43', '#6b2434', '#27416b', '#6a4c1c', '#8a3d1d', '#3b4048', '#a3161c'];
// Genres qui ont leur propre dessin : sans photo choisie, ils n'empruntent pas la première image.
export const DRAWN_STYLES = ['thriller', 'leather', 'print', 'arms'];

// « François Eiselé, les deux guerres d'un Lorrain » : le nom, puis le sous-titre.
export function splitTitle(title = '') {
  const cut = title.search(/\s*[,:]\s+/);
  if (cut < 3) return { main: title.replace(/\s*\(.*\)$/, ''), sub: (title.match(/\((.*)\)$/) || [])[1] || '' };
  const sub = title.slice(cut).replace(/^\s*[,:]\s+/, '');
  return { main: title.slice(0, cut), sub: sub.charAt(0).toUpperCase() + sub.slice(1) };
}
// Biographie : le prénom petit, le nom en très grand.
export function splitName(main) {
  const words = main.trim().split(/\s+/);
  return words.length < 2 ? { first: '', last: main } : { first: words.slice(0, -1).join(' '), last: words.at(-1) };
}
