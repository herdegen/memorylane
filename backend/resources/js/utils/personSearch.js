// Recherche de personnes tolérante : insensible aux accents et à la casse
// (« eloise » → « Éloïse »), puis tolérante aux fautes de frappe légères
// (« matieu » → « Matthieu »). Tout se fait côté client : les listes de
// personnes sont déjà chargées entièrement (~quelques centaines de fiches).

// Minuscules, sans diacritiques ; tirets, apostrophes et ponctuation valent une
// espace (« marie anne » = « Marie-Anne »).
export function normalize(str) {
  return (str ?? '')
    .toString()
    .normalize('NFD')
    .replace(/[̀-ͯ]/g, '') // supprime les diacritiques
    .toLowerCase()
    .replace(/[^\p{L}\p{N}]+/gu, ' ')
    .trim();
}

// Distance d'édition minimale pour retrouver `q` comme sous-chaîne approximative
// de `t` (fenêtre glissante : le match peut commencer et finir n'importe où dans
// `t`). Renvoie 0 si `q` est une sous-chaîne exacte de `t` — un seul mécanisme
// couvre donc la correspondance exacte (phase 1) et les fautes légères (phase 2).
function fuzzySubstringDistance(q, t) {
  const m = q.length;
  const n = t.length;
  if (m === 0) return 0;
  if (n === 0) return m;

  // Ligne 0 remplie de 0 : la correspondance peut démarrer à n'importe quel
  // indice de `t` sans coût.
  let prev = new Array(n + 1).fill(0);
  for (let i = 1; i <= m; i++) {
    const cur = new Array(n + 1);
    cur[0] = i; // supprimer les i premiers caractères de `q`
    for (let j = 1; j <= n; j++) {
      const cost = q[i - 1] === t[j - 1] ? 0 : 1;
      cur[j] = Math.min(
        prev[j] + 1, // suppression dans q
        cur[j - 1] + 1, // insertion
        prev[j - 1] + cost, // substitution / correspondance
      );
    }
    prev = cur;
  }
  // Meilleure fin de fenêtre possible.
  return Math.min(...prev);
}

// Nombre de fautes tolérées selon la longueur de la requête : court = strict
// (évite le bruit en début de frappe), long = plus permissif. Réglé pour
// rattraper des fautes courantes comme « matieu » → « matthieu » (2 lettres
// manquantes) sans exploser les faux positifs.
function typoBudget(len) {
  if (len <= 2) return 0;
  if (len <= 4) return 1;
  if (len <= 7) return 2;
  return 3;
}

// True si `query` correspond à `text` (accents/casse ignorés, fautes légères OK).
export function matchesPerson(query, text) {
  const q = normalize(query);
  if (!q) return true;
  return fuzzySubstringDistance(q, normalize(text)) <= typoBudget(q.length);
}

// Textes cherchables d'une personne : son nom affiché, et prénom + nom de jeune
// fille (« Marie Hofe » trouve Marie CHRIST née HOFE).
function searchableNames(person, name) {
  const names = [normalize(name)];
  if (person?.maiden_name) names.push(normalize(`${person.first_name || ''} ${person.maiden_name}`));
  return names.filter(Boolean);
}

// Correspondance d'une personne avec la recherche, ou null si elle n'en a pas.
// tier (plus bas = meilleur, aligné sur App\Support\PersonRanking) :
//   0 chaque mot tapé est un mot du nom ou en commence un (« marie », « marie
//     an ») : vraie correspondance, c'est la proximité qui départage ;
//   1 les mots tapés sont contenus ailleurs dans le nom (« anne » → Jeanne) ;
//   2 à une faute de frappe près.
export function personMatch(query, person, name = person?.name) {
  const q = normalize(query);
  const names = searchableNames(person, name);
  if (!names.length) return null;
  if (!q) return { tier: 0, dist: 0, len: names[0].length };

  const tokens = q.split(' ');
  const words = names.join(' ').split(' ');
  const len = Math.min(...names.map((n) => Math.abs(n.length - q.length)));
  if (tokens.every((tok) => words.some((w) => w.startsWith(tok)))) return { tier: 0, dist: 0, len };
  if (tokens.every((tok) => words.some((w) => w.includes(tok)))) return { tier: 1, dist: 0, len };

  const dist = Math.min(...names.map((n) => fuzzySubstringDistance(q, n)));
  return dist <= typoBudget(q.length) ? { tier: 2, dist, len } : null;
}

// Filtre + trie des personnes : les vraies correspondances d'abord, rangées par
// proximité de parenté avec le compte connecté (`proximity`, plus petit = plus
// proche) — taper « marie » donne sa grand-mère Marie-Anne avant une lointaine
// « Marie NEU ». À proximité égale ou inconnue, le nom le plus près du texte
// tapé. `getName` et `getPerson` s'adaptent aux listes d'une autre forme ; les
// items d'origine sont renvoyés tels quels. Requête vide → liste inchangée.
export function searchPeople(query, items, getName = (p) => p?.name ?? '', getPerson = (p) => p) {
  if (!normalize(query)) return items;

  const scored = [];
  for (const item of items) {
    const person = getPerson(item);
    const match = personMatch(query, person, getName(item));
    if (match) scored.push({ item, ...match, proximity: person?.proximity ?? Infinity });
  }
  scored.sort((a, b) => a.tier - b.tier
    || a.dist - b.dist
    || (a.proximity === b.proximity ? 0 : a.proximity - b.proximity)
    || a.len - b.len);
  return scored.map((s) => s.item);
}
