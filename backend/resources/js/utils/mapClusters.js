// Regroupements de la carte des albums : à chaque zoom, les albums trop
// proches pour être touchés séparément forment un seul rond chiffré. Rien ne
// se recouvre : c'est la règle qui guide ce fichier (fonctions pures).

const R = Math.PI / 180;
export function distanceKm(a, b) {
  const h = Math.sin(((b[0] - a[0]) * R) / 2) ** 2
    + Math.cos(a[0] * R) * Math.cos(b[0] * R) * Math.sin(((b[1] - a[1]) * R) / 2) ** 2;
  return 12742 * Math.asin(Math.sqrt(h));
}

const median = (values) => {
  const v = [...values].sort((x, y) => x - y);
  return v.length ? v[Math.floor(v.length / 2)] : 0;
};

/**
 * Zone principale : les points à moins de CORE_KM du centre médian. Sépare
 * les lointains (un voyage au bout du monde ne doit pas dézoomer la carte de
 * tous les autres). Souvenirs vraiment partagés entre deux continents : tout
 * est principal. Même règle que la carte de la télévision.
 */
const CORE_KM = 1200;
export function splitCore(items) {
  const at = (i) => [i.lat, i.lng];
  const middle = [median(items.map((i) => i.lat)), median(items.map((i) => i.lng))];
  const core = items.filter((i) => distanceKm(at(i), middle) <= CORE_KM);
  if (core.length < items.length * 0.6) return { core: items, far: [] };
  return { core, far: items.filter((i) => !core.includes(i)) };
}

/** Diamètre d'un rond : assez grand pour le doigt, un peu plus quand il compte beaucoup. */
export const clusterSize = (n) => (n >= 15 ? 58 : n >= 8 ? 52 : n >= 4 ? 48 : 44);
export const SINGLE_SIZE = 48;

/**
 * Groupes d'albums à l'écran. `project` : (lat, lng) → {x, y} en pixels.
 * Le lieu le plus fourni attire ses voisins et garde sa place (« Paris »
 * reste sur Paris).
 */
export function clusterItems(items, project, radius = 62) {
  const spots = new Map();
  for (const item of items) {
    const key = `${item.lat.toFixed(4)},${item.lng.toFixed(4)}`;
    if (!spots.has(key)) spots.set(key, { key, lat: item.lat, lng: item.lng, items: [], pt: project(item.lat, item.lng) });
    spots.get(key).items.push(item);
  }
  // Poids d'un lieu = albums à portée : le cœur d'une région passe avant un
  // lieu isolé de même taille.
  const all = [...spots.values()];
  const near = (a, b) => Math.hypot(a.pt.x - b.pt.x, a.pt.y - b.pt.y) < radius;
  for (const s of all) s.weight = all.reduce((n, o) => n + (near(s, o) ? o.items.length : 0), 0);
  all.sort((a, b) => b.weight - a.weight || b.items.length - a.items.length || a.key.localeCompare(b.key));

  const groups = [];
  for (const s of all) {
    const home = groups
      .filter((g) => near(g, s))
      .sort((a, b) => Math.hypot(a.pt.x - s.pt.x, a.pt.y - s.pt.y) - Math.hypot(b.pt.x - s.pt.x, b.pt.y - s.pt.y))[0];
    if (home) home.items.push(...s.items);
    else groups.push({ key: s.key, lat: s.lat, lng: s.lng, pt: s.pt, items: [...s.items] });
  }
  return groups.sort((a, b) => b.items.length - a.items.length || a.key.localeCompare(b.key));
}

/** « Saint-Malo, France » → « Saint-Malo ». */
export const shortPlace = (place) => String(place || '').split(',')[0].trim();

/** Ville la plus présente d'un groupe, et s'il en couvre plusieurs. */
export function placeOf(items) {
  const counts = new Map();
  for (const i of items) {
    const p = shortPlace(i.place);
    if (p) counts.set(p, (counts.get(p) || 0) + 1);
  }
  const top = [...counts.entries()].sort((a, b) => b[1] - a[1] || a[0].localeCompare(b[0]))[0];
  return { name: top ? top[0] : null, several: counts.size > 1 };
}

const hits = (a, b) => a[0] < b[2] && b[0] < a[2] && a[1] < b[3] && b[1] < a[3];

/**
 * Étiquettes affichables sans en recouvrir une autre ni un repère, dans
 * l'ordre donné (les premiers sont servis d'abord). Rectangles
 * [gauche, haut, droite, bas] en pixels.
 */
export function visibleLabels(entries) {
  const taken = entries.map((e) => e.body);
  const shown = new Set();
  entries.forEach((e, i) => {
    if (!e.label) return;
    if (taken.some((t, k) => k !== i && hits(t, e.label))) return;
    shown.add(e.key);
    taken.push(e.label);
  });
  return shown;
}
