// Langue probable d'un texte (fr, de, en, es) d'après ses petits mots, comme
// App\Support\TextLanguage côté serveur. Null si on ne sait pas.
const WORDS = {
  fr: 'le la les des est et une du que qui dans pour sur avec pas au il elle son sa ses à été leur mais nous',
  de: 'der die das und ist den dem des ein eine mit von zu auf nicht sich im auch wird wurde für bei als seine ihre',
  en: 'the and of to is was in that with for his her on at by from were which this are',
  es: 'el los las y es de una que en con por para del su sus se fue como pero lo',
};
const SETS = Object.fromEntries(Object.entries(WORDS).map(([k, v]) => [k, new Set(v.split(' '))]));

export function detectLanguage(text) {
  const words = String(text || '').toLowerCase().split(/[^\p{L}]+/u).filter(Boolean);
  if (words.length < 4) return null;
  const scores = Object.entries(SETS).map(([lang, set]) => [lang, words.filter((w) => set.has(w)).length]).sort((a, b) => b[1] - a[1]);
  const [[best, n1], [, n2]] = scores;
  return n1 >= 2 && n1 > n2 * 1.3 ? best : null;
}
