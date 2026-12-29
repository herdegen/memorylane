import { t } from '@/i18n';

// Album qui couvre plusieurs époques (jeunesse, archives) : ses photos rangées
// par année, ou par décennie quand il n'y aurait qu'une ou deux photos par
// année. Une photo datée « années 1960 » garde ce titre, avant 1961.
const PER_YEAR = 3; // en moyenne, pour garder les années

const isPinned = (m) => m.pivot?.pin_order !== null && m.pivot?.pin_order !== undefined;
const yearOf = (m) => (m.taken_at ? new Date(m.taken_at).getFullYear() : null);

/**
 * @param {Array<object>} media  Médias de l'album, dans l'ordre du serveur.
 * @returns {Array<{ key: string, title: string, media: Array<object> }>|null}
 *   null : une seule époque, pas d'intertitres.
 */
export function yearGroups(media) {
  const dated = media.filter((m) => !isPinned(m) && yearOf(m) !== null);
  const years = dated.map(yearOf);
  if (!dated.length || Math.max(...years) - Math.min(...years) < 2) return null;

  const decadeOf = (y) => Math.floor(y / 10) * 10;
  const byYear = (m) => (m.taken_at_precision === 'decade' ? `d${decadeOf(yearOf(m))}` : `y${yearOf(m)}`);
  const perYear = dated.length / new Set(dated.map(byYear)).size;
  const keyOf = perYear >= PER_YEAR ? byYear : (m) => `d${decadeOf(yearOf(m))}`;
  // « Années 1960 » avant 1960, elle-même avant 1961.
  const rank = (key) => (key === 'pinned' ? -Infinity : key === 'none' ? Infinity : Number(key.slice(1)) - (key[0] === 'd' ? 0.5 : 0));
  const title = (key) => {
    if (key === 'pinned') return t('À la une');
    if (key === 'none') return t('Sans date');
    return key[0] === 'd' ? t('Années :decade', { decade: key.slice(1) }) : key.slice(1);
  };

  const groups = new Map();
  for (const m of media) {
    const key = isPinned(m) ? 'pinned' : yearOf(m) === null ? 'none' : keyOf(m);
    if (!groups.has(key)) groups.set(key, []);
    groups.get(key).push(m);
  }
  // Un seul appareil mal réglé ne fait pas un album de plusieurs époques ; et
  // une époque par photo, ce serait plus de titres que d'images.
  const sizes = [...groups].filter(([key]) => key !== 'pinned').map(([, items]) => items.length);
  const total = sizes.reduce((a, n) => a + n, 0);
  if (sizes.length < 2 || Math.max(...sizes) > total * 0.95 || total / sizes.length < 2) return null;

  return [...groups].sort(([a], [b]) => rank(a) - rank(b)).map(([key, items]) => ({ key, title: title(key), media: items }));
}
