// Réseau en cercles : une personne au centre, les autres sur des anneaux, du
// plus proche au plus lointain. La place dit deux choses à la fois :
//   - l'anneau : la parenté, rapprochée par le nombre de photos ensemble ;
//   - l'angle : la branche (chacun à côté de ceux par qui il est lié).
// Fonction pure : les mêmes données donnent toujours le même dessin.

const KEEP_CLOSE = 40; // photos ensemble qui rapprochent d'un anneau

// Longueur d'un chemin de parenté, comptée comme on la ressent : frère = 1,
// oncle et neveu = 2, cousin = 3 ; passer au conjoint ne coûte rien, sauf
// depuis la personne du centre.
export function kinRing(steps) {
  let cost = 0;
  let up = 0;
  let down = 0;
  const flush = () => { cost += up + down - (up && down ? 1 : 0); up = 0; down = 0; };
  steps.forEach((s, i) => {
    if (s === 'p') { if (down) flush(); up++; } else if (s === 'c') down++;
    else { flush(); if (i === 0) cost += 1; }
  });
  flush();
  return Math.max(1, cost);
}

// Parcours en largeur depuis le centre : { id: { via, steps } }. L'ordre des
// voisins (père, mère, conjoint, enfants) fixe celui des branches.
export function kinPaths(centerId, kin) {
  const found = { [centerId]: { via: null, steps: [] } };
  const queue = [centerId];
  while (queue.length) {
    const id = queue.shift();
    for (const [next, type] of kin[id] ?? []) {
      if (found[next]) continue;
      found[next] = { via: id, steps: [...found[id].steps, type] };
      queue.push(next);
    }
  }
  return found;
}

/**
 * Qui est où, avant tout dessin : { id: { ring, parent, branch } }.
 * branch : première personne du chemin depuis le centre, ou null (hors famille).
 */
export function placePeople(centerId, nodes, edges, kin) {
  const paths = kinPaths(centerId, kin);
  const present = new Set(nodes.map((n) => n.id));
  const together = {};
  const strongest = {};
  edges.forEach((e) => {
    if (e.kind !== 'photo') return;
    if (e.source === centerId) together[e.target] = e.weight;
    if (e.target === centerId) together[e.source] = e.weight;
    for (const [a, b] of [[e.source, e.target], [e.target, e.source]]) {
      if (paths[b] && (!strongest[a] || e.weight > strongest[a][1])) strongest[a] = [b, e.weight];
    }
  });

  const placed = {};
  nodes.forEach((n) => {
    if (n.id === centerId) return;
    const w = together[n.id] ?? 0;
    const path = paths[n.id];
    if (path) {
      let ring = kinRing(path.steps);
      if (w >= KEEP_CLOSE && ring > 2) ring -= 1;
      // Accroché à la personne la plus proche du chemin qui est sur le dessin.
      let parent = path.via;
      while (parent && parent !== centerId && !present.has(parent)) parent = paths[parent].via;
      let branch = n.id;
      while (paths[branch].via !== centerId) branch = paths[branch].via;
      placed[n.id] = { ring, parent: parent ?? centerId, branch, together: w, steps: path.steps };
    } else if (w > 0) {
      placed[n.id] = { ring: w >= 30 ? 2 : w >= 10 ? 3 : 4, parent: centerId, branch: null, together: w, steps: null };
    } else if (strongest[n.id]) {
      placed[n.id] = { ring: null, parent: strongest[n.id][0], branch: null, together: 0, steps: null };
    }
  });
  // Connu seulement par quelqu'un d'autre : l'anneau d'après le sien.
  Object.values(placed).forEach((p) => {
    if (p.ring === null) p.ring = Math.max(4, (placed[p.parent]?.ring ?? 3) + 1);
  });
  return placed;
}

/**
 * Positions des personnes montrées. gap : place d'un visage et de son prénom.
 * @returns {{ positions: Record<string,{x,y}>, radii: number[], parentOf: Record<string,string> }}
 */
export function radialPositions(centerId, shown, placed, { gap = 92, step = 150 } = {}) {
  const ids = shown.filter((id) => id !== centerId && placed[id]);
  const visible = new Set([centerId, ...ids]);
  const parentOf = {};
  const children = {};
  ids.forEach((id) => {
    let parent = placed[id].parent;
    while (parent !== centerId && !visible.has(parent)) parent = placed[parent]?.parent ?? centerId;
    parentOf[id] = parent;
    (children[parent] ??= []).push(id);
  });

  // Une part de cercle à chacun, selon le nombre de personnes derrière lui.
  const weight = {};
  const seen = new Set();
  const measure = (id) => {
    if (seen.has(id)) return 0;
    seen.add(id);
    weight[id] = Math.max(1, (children[id] ?? []).reduce((sum, c) => sum + measure(c), 0));
    return weight[id];
  };
  measure(centerId);
  const angle = {};
  const lastStep = (id) => placed[id].steps?.at(-1);
  const spread = (id, from, to) => {
    let at = from;
    const list = children[id] ?? [];
    const total = list.reduce((sum, c) => sum + weight[c], 0) || 1;
    let before = null;
    list.forEach((c) => {
      const part = ((to - from) * weight[c]) / total;
      angle[c] = at + part / 2;
      // Les deux parents d'une même personne se touchent, à la frontière de
      // leurs parts : leurs enfants partent du même endroit.
      if (before && lastStep(before) === 'p' && lastStep(c) === 'p') {
        angle[before] = at - 0.01;
        angle[c] = at + 0.01;
      }
      spread(c, at, at + part);
      at += part;
      before = c;
    });
    // Un conjoint se tient à côté du sien, quand ils sont sur le même anneau.
    list.forEach((c) => {
      if (id !== centerId && lastStep(c) === 's' && placed[c].ring === placed[id].ring) angle[c] = angle[id] + 0.005;
    });
  };
  spread(centerId, -Math.PI, Math.PI);

  const rings = {};
  ids.forEach((id) => { (rings[placed[id].ring] ??= []).push(id); });
  const radii = [];
  const positions = { [centerId]: { x: 0, y: 0 } };
  let radius = 0;
  Object.keys(rings).map(Number).sort((a, b) => a - b).forEach((ring) => {
    const list = rings[ring].sort((a, b) => angle[a] - angle[b]);
    const n = list.length;
    // L'anneau s'élargit pour que personne ne se touche.
    radius = Math.max(radius + step, (n * gap) / (2 * Math.PI * 0.94));
    radii.push(radius);
    const min = n > 1 ? Math.min((2 * Math.PI) / n, gap / radius) : 0;
    const at = list.map((id) => angle[id]);
    for (let pass = 0; pass < 200 && n > 1; pass++) {
      let moved = 0;
      for (let i = 0; i < n; i++) {
        const j = (i + 1) % n;
        const distance = at[j] - at[i] + (j === 0 ? 2 * Math.PI : 0);
        if (distance < min - 1e-4) {
          const push = (min - distance) / 2;
          at[i] -= push;
          at[j] += push;
          moved += push;
        }
      }
      if (moved < 1e-3) break;
    }
    list.forEach((id, i) => { positions[id] = { x: Math.cos(at[i]) * radius, y: Math.sin(at[i]) * radius }; });
  });
  return { positions, radii, parentOf };
}
