// Outils de la liseuse des documents (DocumentReader).

/**
 * Texte lu automatiquement : les mots coupés en fin de ligne sont recollés
 * (« docu-\nment », « docu- ment ») et les retours à la ligne de la colonne
 * de journal deviennent des espaces.
 */
export function cleanOcr(text) {
  return String(text ?? '')
    .replace(/(\p{Ll})-[ \t]*\n[ \t]*(\p{Ll})/gu, '$1$2')
    .replace(/(\p{Ll})- (\p{Ll})/gu, '$1$2')
    .replace(/[ \t]*\n[ \t]*/g, ' ')
    .replace(/ {2,}/g, ' ');
}

// Sans accents ni majuscules, caractère par caractère (pour garder les positions).
const fold = (c) => c.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase();

/** Positions [début, fin[ de $query dans $text, sans tenir compte des accents ni des majuscules. */
export function findMatches(text, query) {
  const needle = [...String(query ?? '')].map(fold).join('');
  if (!needle) return [];
  let folded = '';
  const origin = []; // index dans folded → index dans text
  let i = 0;
  for (const ch of String(text ?? '')) {
    const f = fold(ch);
    for (let k = 0; k < f.length; k += 1) origin.push(i);
    folded += f;
    i += ch.length;
  }
  origin.push(i);
  const out = [];
  let from = 0;
  for (;;) {
    const at = folded.indexOf(needle, from);
    if (at < 0) break;
    const end = at + needle.length;
    const endOrig = end < origin.length - 1 ? origin[end] : i;
    out.push([origin[at], endOrig]);
    from = end;
  }
  return out;
}

const esc = (s) => s.replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));

/** Mot probablement mal lu par la lecture automatique. */
export function isDoubtful(token) {
  const w = token.replace(/^[«(“"‚„]+/, '').replace(/[.,;:!?»)”"]+$/, '');
  if (!w) return false;
  if (/[|¦©®¤~_\\<>{}=■•□]/.test(w)) return true;
  if (/^[‘'`]/.test(w)) return true;
  // Lettres et chiffres mêlés (« I1 », « 5G »), sauf 1er, 2e, 14h30, n°3…
  if (/\d/.test(w) && /\p{L}/u.test(w) && !/^\d+(er|re|e|ème|eme|nd|nde|es|h\d*|°)?$/iu.test(w) && !/^n°\d+$/iu.test(w)) return true;
  // Une lettre isolée (hors « a », « à », « y », « ô »).
  if ([...w].length === 1 && /\p{L}/u.test(w) && !/[aàyôAÀYÔ]/u.test(w)) return true;
  // Majuscule au milieu d'un mot en minuscules (« extrêAvee »).
  if (/\p{Ll}\p{Lu}\p{Ll}/u.test(w)) return true;
  return false;
}

/**
 * HTML d'un paragraphe : résultats de recherche surlignés, sinon (texte lu
 * automatiquement, pas encore relu) mots douteux soulignés.
 */
export function paragraphHtml(text, { query = '', doubts = false } = {}) {
  const src = String(text ?? '');
  if (query) {
    let html = '';
    let last = 0;
    for (const [a, b] of findMatches(src, query)) {
      html += esc(src.slice(last, a)) + '<mark>' + esc(src.slice(a, b)) + '</mark>';
      last = b;
    }
    return html + esc(src.slice(last));
  }
  if (doubts) {
    return src.split(/(\s+)/).map((tok) => (tok.trim() && isDoubtful(tok) ? `<span class="doc-doubt">${esc(tok)}</span>` : esc(tok))).join('');
  }
  return esc(src);
}

// Mots très fréquents : suffisent à reconnaître la langue d'un texte.
const LANGS = [
  ['de', /\b(und|der|die|das|nicht|mit|wurde|eine?|auf|im|für)\b/gi],
  ['en', /\b(the|and|of|with|was|were|this|that)\b/gi],
  ['es', /\b(el|los|las|que|del|con|por|una)\b/gi],
  ['it', /\b(il|della|che|con|per|una|gli|sono)\b/gi],
  ['la', /\b(et|est|in|anno|filius|filia|uxor|qui|quae)\b/gi],
];

/** Code de la langue d'un texte (de, en, es, it, la), ou null. */
export function guessLanguage(text) {
  const sample = String(text ?? '').slice(0, 20000);
  const words = Math.max(1, (sample.match(/\p{L}+/gu) || []).length);
  let best = null;
  let bestScore = 0;
  for (const [name, re] of LANGS) {
    const n = (sample.match(re) || []).length / words;
    if (n > bestScore) {
      best = name;
      bestScore = n;
    }
  }
  return bestScore > 0.04 ? best : null;
}
