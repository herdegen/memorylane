/**
 * Notes d'une fiche : l'essentiel (métier, vie, souvenirs) d'un côté, ce qui
 * sert à la recherche (sources, variantes, dates à vérifier) de l'autre.
 *
 * Les notes sont du texte libre, enrichi au fil des imports (Geneanet,
 * tableaux familiaux…). Tri ligne à ligne, à l'affichage seulement : le texte
 * enregistré ne change pas. Une ligne qu'on ne reconnaît pas reste dans
 * l'essentiel — on ne cache jamais ce que la famille a écrit à la main.
 */

// D'où vient l'information.
const SOURCE = [
  /^\(?sources?\b[^:]{0,60}:/i,
  /^sources?(?:\s+geneanet\b.*)?$/i,
  /^geneanet, arbre de\b/i,
  /^d[’'](?:après|apres) l[’']arbre\b.*:$/i,
  /^fiche geneanet\b/i,
  /^arbres? (?:geneanet|de descendance|« ?mixte familial)/i,
  /^(?:tableaux familiaux|fiches familiales|feuilles de dates)\b/i,
  /^biographies d[’']annick\b/i,
  /^recherches de\b.*\(.*\)\.?$/i,
  /^informations de\b.*\((?:mail|message)\b/i,
  /^(?:complété|fusion|correctif)\s.{0,12}\d{1,2}\/\d{1,2}\/\d{4}/i,
  /^\(?(?:d[’']après\s+)?https?:\/\/\S+$/i,
];

// Ce qui se discute : variantes, vérifications, état civil déjà affiché plus haut.
const REMARK = [
  /^(?:autres? versions?|variantes?)\b/i,
  /^(?:dates?|naissance|décès)\s[^.]{0,60}(?:illisible|à confirmer|à vérifier|approximative)/i,
  /^(?:naissance|décès|baptême)\s*(?::|vers\s)/i,
  /^nom écrit\b/i,
  /^nom de famille inconnu/i,
  /^vérifié\s/i,
  /^lignée\s*:/i,
  // « Né en 1819, décédé en 1890. » : les dates sont déjà sous le nom.
  /^(?:née?|décédée?|morte?)(?:,?\s+(?:et|née?|décédée?|morte?|en|vers|avant|après|\d{3,4}))+(?:\s+\(années seules\))?\.?$/i,
];

const JOB = /^métier\s*:\s*/i;
const plain = (s) => s.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().replace(/[^a-z0-9]+/g, ' ').trim();

/** @returns {{ essential: string[], remarks: string[], sources: string[] }} lignes d'origine, sans doublon */
export function splitNotes(notes) {
  const out = { essential: [], remarks: [], sources: [] };
  const seen = new Set();
  for (const raw of String(notes ?? '').split(/\r?\n/)) {
    const line = raw.trim();
    if (!line || seen.has(line)) continue;
    seen.add(line);
    if (SOURCE.some((r) => r.test(line))) out.sources.push(line);
    else if (REMARK.some((r) => r.test(line))) out.remarks.push(line);
    else out.essential.push(line);
  }
  // « Métier : Commerçant » alors qu'une autre ligne dit déjà « Commerçant. »
  out.essential = out.essential.filter((line, i, all) => !JOB.test(line)
    || !all.some((other, j) => j !== i && !(JOB.test(other) && j > i)
      && ` ${plain(other.replace(JOB, ''))} `.includes(` ${plain(line.replace(JOB, ''))} `)));
  return out;
}

/**
 * Découpe une ligne en morceaux texte / lien : « Arbre Geneanet hofber
 * (https://gw.geneanet.org/…) » → « Arbre Geneanet hofber » suivi d'un lien
 * court, au lieu de l'adresse entière.
 *
 * @returns {Array<{ text: string } | { href: string, label: string }>}
 */
export function linkParts(line) {
  const parts = [];
  let last = 0;
  for (const m of line.matchAll(/\s?\((https?:\/\/[^\s()]+)\)|https?:\/\/[^\s()]+/g)) {
    let href = m[1] ?? m[0];
    let end = m.index + m[0].length;
    if (!m[1]) {
      const tail = href.match(/[.,;:!?»]+$/)?.[0] ?? '';
      href = href.slice(0, href.length - tail.length);
      end -= tail.length;
    }
    if (m.index > last) parts.push({ text: line.slice(last, m.index) });
    parts.push({ href, label: hostOf(href) });
    last = end;
  }
  if (last < line.length) parts.push({ text: line.slice(last) });
  return parts;
}

function hostOf(href) {
  try {
    return new URL(href).hostname.replace(/^(?:www|gw)\./, '');
  } catch {
    return href;
  }
}
