// « Les plus belles » d'un gros album : une quarantaine de photos (environ
// trois minutes), dans l'ordre. Toutes les favorites (« À la une ») y sont,
// même s'il y en a plus de quarante. Le reste de l'album est découpé en
// tranches égales et chacune donne sa meilleure photo, celles où l'on
// reconnaît du monde d'abord. Une part de hasard varie ces dernières.
export const BEST_COUNT = 40;

const isPinned = (m) => m.pivot?.pin_order !== null && m.pivot?.pin_order !== undefined;
const score = (m) => Math.min(4, m.matched_faces_count || 0) + Math.random() * 2;

/** `media` : dans l'ordre voulu à l'écran. */
export function bestPhotos(media, count = BEST_COUNT) {
  const photos = media.filter((m) => m.type === 'photo');
  if (photos.length <= count) return photos;

  const kept = new Set(photos.filter(isPinned));
  // Une seule photo par groupe de photos presque identiques.
  const groups = new Set([...kept].map((m) => m.similar_group_id).filter(Boolean));
  const others = photos.filter((m) => !kept.has(m));
  const room = Math.max(0, count - kept.size);
  for (let i = 0; i < room; i++) {
    let best = null;
    let bestScore = -1;
    for (const m of others.slice(Math.floor((i * others.length) / room), Math.floor(((i + 1) * others.length) / room))) {
      if (m.similar_group_id && groups.has(m.similar_group_id)) continue;
      const s = score(m);
      if (s > bestScore) [best, bestScore] = [m, s];
    }
    if (best) {
      kept.add(best);
      if (best.similar_group_id) groups.add(best.similar_group_id);
    }
  }
  return photos.filter((m) => kept.has(m));
}
