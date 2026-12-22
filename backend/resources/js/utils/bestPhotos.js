// « Les plus belles » d'un gros album : une quarantaine de photos (environ
// trois minutes) réparties sur toute sa durée, dans l'ordre. L'album est
// découpé en tranches égales et chacune donne sa meilleure photo : à la une
// d'abord, puis celles où l'on reconnaît du monde. Une part de hasard varie la
// sélection d'une fois à l'autre.
export const BEST_COUNT = 40;

const score = (m) => (m.pivot?.pin_order != null ? 10 : 0) + Math.min(4, m.matched_faces_count || 0) + Math.random() * 2;

/** `media` : dans l'ordre voulu à l'écran. */
export function bestPhotos(media, count = BEST_COUNT) {
  const photos = media.filter((m) => m.type === 'photo');
  if (photos.length <= count) return photos;
  const used = new Set();
  const out = [];
  for (let i = 0; i < count; i++) {
    const slice = photos.slice(Math.floor((i * photos.length) / count), Math.floor(((i + 1) * photos.length) / count))
      // Une seule photo par groupe de photos presque identiques.
      .filter((m) => !m.similar_group_id || !used.has(m.similar_group_id));
    let best = null;
    let bestScore = -1;
    for (const m of slice) {
      const s = score(m);
      if (s > bestScore) [best, bestScore] = [m, s];
    }
    if (best) {
      out.push(best);
      if (best.similar_group_id) used.add(best.similar_group_id);
    }
  }
  return out;
}
