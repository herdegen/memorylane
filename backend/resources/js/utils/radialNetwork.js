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
 * @returns {{ positions: Record<string,{x,y,a,d}>, radii: number[], parentOf: Record<string,string> }} a, d : angle et distance au centre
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

  // Le cercle se partage entre des groupes : un couple (ou une personne) et
  // tous ceux qui en viennent. Le couple est au milieu de sa part ; ses
  // descendants devant lui, les ancêtres de l'un et de l'autre sur les côtés.
  const lastStep = (id) => placed[id].steps?.at(-1);
  const of = (id, type) => (children[id] ?? []).filter((c) => (type === 'other' ? !['p', 'c', 's'].includes(lastStep(c)) : lastStep(c) === type));
  const parents = (id) => { const list = of(id, 'p'); return list.length ? [{ who: list, pair: true }] : []; };
  const others = (id) => of(id, 's').map((x) => ({ who: [x] })); // autre union
  const below = (id) => [
    ...of(id, 'c').map((c) => ({ who: [c, ...of(c, 's')] })),
    ...of(id, 'other').map((o) => ({ who: [o] })),
  ];
  const inside = ({ who, pair }) => {
    if (pair && who.length === 2) {
      const [father, mother] = who;
      return [...parents(mother), ...others(mother), ...below(mother), ...below(father), ...others(father), ...parents(father)];
    }
    const [first, ...partners] = who;
    return [
      ...parents(first),
      ...others(first).filter((g) => !partners.includes(g.who[0])),
      ...below(first),
      ...partners.flatMap((s) => [...below(s), ...others(s), ...parents(s)]),
    ];
  };
  const size = (group) => (group.size ??= Math.max(group.who.length, (group.parts = inside(group)).reduce((sum, g) => sum + size(g), 0)));
  const angle = {};
  const spread = (groups, from, to) => {
    const total = groups.reduce((sum, g) => sum + size(g), 0) || 1;
    let at = from;
    groups.forEach((g) => {
      const part = ((to - from) * size(g)) / total;
      // Mère à gauche de ses ancêtres, père de l'autre côté : même ordre.
      const order = g.pair && g.who.length === 2 ? [...g.who].reverse() : g.who;
      order.forEach((id, i) => { angle[id] = at + part / 2 + (i - (order.length - 1) / 2) * 0.01; });
      spread(g.parts, at, at + part);
      at += part;
    });
  };
  const around = [
    ...parents(centerId),
    ...of(centerId, 's').map((s) => ({ who: [s] })),
    ...below(centerId),
  ];
  const everyone = around.reduce((sum, g) => sum + size(g), 0) || 1;
  // Ses parents en haut.
  const start = -Math.PI / 2 - (Math.PI * (around[0] ? size(around[0]) : 0)) / everyone;
  spread(around, start, start + 2 * Math.PI);

  // Sécurité : personne sans place, même dans un arbre inattendu.
  ids.forEach((id) => { angle[id] ??= (angle[parentOf[id]] ?? 0) + 0.02; });

  const rings = {};
  ids.forEach((id) => { (rings[placed[id].ring] ??= []).push(id); });
  const radii = [];
  const positions = { [centerId]: { x: 0, y: 0, a: 0, d: 0 } };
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
    list.forEach((id, i) => { positions[id] = { x: Math.cos(at[i]) * radius, y: Math.sin(at[i]) * radius, a: at[i], d: radius }; });
  });
  return { positions, radii, parentOf };
}

/**
 * Trait d'une personne à celle par qui elle est liée, façon arbre circulaire :
 * il sort vers l'extérieur, longe l'anneau, puis rejoint l'autre. Jamais à
 * travers le centre. Même anneau : le long de l'anneau.
 */
export function branchPath(from, to) {
  if (!from.d || !to.d) return `M${from.x} ${from.y}L${to.x} ${to.y}`;
  let turn = (to.a - from.a) % (2 * Math.PI);
  if (turn > Math.PI) turn -= 2 * Math.PI;
  if (turn < -Math.PI) turn += 2 * Math.PI;
  const arc = (d, x, y) => `A${d} ${d} 0 0 ${turn > 0 ? 1 : 0} ${x.toFixed(1)} ${y.toFixed(1)}`;
  if (Math.abs(from.d - to.d) < 1) return `M${from.x} ${from.y}${arc(from.d, to.x, to.y)}`;
  // Chaque famille longe l'anneau à sa propre hauteur, pour ne pas se confondre.
  const own = Math.abs(Math.sin(from.a * 7.3));
  const d = from.d + (to.d - from.d) * (0.4 + 0.22 * own);
  const at = (a) => [Math.cos(a) * d, Math.sin(a) * d];
  const [x1, y1] = at(from.a);
  const [x2, y2] = at(to.a);
  return `M${from.x} ${from.y}L${x1.toFixed(1)} ${y1.toFixed(1)}${arc(d.toFixed(1), x2, y2)}L${to.x} ${to.y}`;
}
