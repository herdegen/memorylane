// Réseau « qui est souvent avec qui » : la distance entre deux personnes suit
// leur proximité (`near` : photos ensemble, une photo à deux comptant plus
// qu'un groupe, et albums partagés). De proche en proche, chacun se range à
// côté de ceux avec qui il est vraiment ; les branches se séparent seules.
import { forceCollide, forceLink, forceManyBody, forceRadial, forceSimulation } from 'd3-force';

export const NEAREST = 40; // personnes montrées d'emblée
const LINKS_EACH = 3; // liens gardés par personne, les plus forts : au-delà, une pelote

/** Longueur d'un lien : courte quand on est souvent ensemble. */
export const linkLength = (near) => 90 + 330 / (1 + near ** 0.65);

/**
 * Chemin le plus « proche » du centre à chacun : { id: { cost, via } }.
 * `via` : par qui il est relié (sa grand-mère, puis les parents de celle-ci).
 */
export function closestPaths(centerId, ids, edges) {
  const next = Object.fromEntries(ids.map((id) => [id, []]));
  edges.forEach((e) => {
    if (!next[e.source] || !next[e.target] || !e.near) return;
    // Au carré : deux pas entre très proches valent mieux qu'un lien ténu.
    const cost = linkLength(e.near) ** 2;
    next[e.source].push([e.target, cost, e.near]);
    next[e.target].push([e.source, cost, e.near]);
  });
  const found = {};
  const open = { [centerId]: { cost: 0, via: null } };
  for (;;) {
    let best = null;
    for (const id in open) if (best === null || open[id].cost < open[best].cost) best = id;
    if (best === null) break;
    found[best] = open[best];
    delete open[best];
    for (const [id, cost] of next[best] ?? []) {
      const total = found[best].cost + cost;
      if (!found[id] && (!open[id] || total < open[id].cost)) open[id] = { cost: total, via: best };
    }
  }
  return found;
}

/** Placement de tout le monde, une fois : { id: { x, y, rank, via } } et liens gardés. */
export function photoLayout(centerId, ids, edges) {
  const paths = closestPaths(centerId, ids, edges);
  const known = ids.filter((id) => paths[id]).sort((a, b) => paths[a].cost - paths[b].cost);

  const best = {};
  edges.forEach((e) => {
    if (!e.near || !paths[e.source] || !paths[e.target]) return;
    (best[e.source] ??= []).push(e);
    (best[e.target] ??= []).push(e);
  });
  const kept = new Map();
  known.forEach((id) => {
    const list = (best[id] ?? []).sort((a, b) => b.near - a.near);
    list.slice(0, LINKS_EACH).forEach((e) => kept.set(`${e.source}|${e.target}`, e));
    const up = list.find((e) => e.source === paths[id].via || e.target === paths[id].via);
    if (up) kept.set(`${up.source}|${up.target}`, up);
  });

  // Départ en éventail autour de celui par qui on est relié : le calcul n'a
  // plus qu'à ajuster, et les mêmes données donnent toujours le même dessin.
  const children = {};
  known.forEach((id) => { if (paths[id].via) (children[paths[id].via] ??= []).push(id); });
  const weight = {};
  [...known].reverse().forEach((id) => { weight[id] = Math.max(1, (children[id] ?? []).reduce((sum, c) => sum + weight[c], 0)); });
  const start = { [centerId]: { x: 0, y: 0 } };
  const fan = (id, from, to, depth) => {
    let at = from;
    (children[id] ?? []).forEach((c) => {
      const part = ((to - from) * weight[c]) / weight[id];
      const a = at + part / 2;
      start[c] = { x: Math.cos(a) * depth * 260, y: Math.sin(a) * depth * 260 };
      fan(c, at, at + part, depth + 1);
      at += part;
    });
  };
  fan(centerId, -Math.PI, Math.PI, 1);

  // Distance au centre : l'ordre de proximité, et assez de place pour chacun
  // (surface constante par personne). Ferme pour les plus proches, souple
  // au-delà, où ce sont les liens entre eux qui dessinent les branches.
  const reach = Object.fromEntries(known.map((id, rank) => [id, rank < NEAREST ? 98 * Math.sqrt(rank + 0.9) : 118 * Math.sqrt(rank)]));
  const isNear = Object.fromEntries(known.map((id, rank) => [id, rank < NEAREST]));

  const nodes = known.map((id) => ({ id, ...start[id], ...(id === centerId ? { fx: 0, fy: 0 } : {}) }));
  const links = [...kept.values()].map((e) => ({ source: e.source, target: e.target, near: e.near }));
  const degree = {};
  links.forEach((l) => { degree[l.source] = (degree[l.source] ?? 0) + 1; degree[l.target] = (degree[l.target] ?? 0) + 1; });
  const sim = forceSimulation(nodes)
    .force('link', forceLink(links).id((d) => d.id)
      .distance((l) => linkLength(l.near))
      .strength((l) => (0.25 + 0.75 * (l.near / (l.near + 2))) / Math.sqrt(Math.min(degree[l.source.id], degree[l.target.id]))))
    .force('charge', forceManyBody().strength(-1100).distanceMax(900))
    .force('collide', forceCollide(62).iterations(4))
    .force('reach', forceRadial((d) => reach[d.id], 0, 0).strength((d) => (isNear[d.id] ? 0.9 : 0.12)))
    .stop();
  for (let i = 0; i < 420; i++) sim.tick();

  const placed = {};
  nodes.forEach((n, rank) => { placed[n.id] = { x: n.x, y: n.y, rank, via: paths[n.id].via }; });
  // Relié à personne de ce groupe : sur le pourtour.
  const edge = Math.max(300, ...nodes.map((n) => Math.hypot(n.x, n.y))) + 160;
  const apart = ids.filter((id) => !placed[id]);
  apart.forEach((id, i) => {
    const a = (i / apart.length) * 2 * Math.PI;
    placed[id] = { x: Math.cos(a) * edge, y: Math.sin(a) * edge, rank: nodes.length + i, via: null };
  });
  return { placed, links: [...kept.values()] };
}
